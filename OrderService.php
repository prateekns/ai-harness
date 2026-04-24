<?php

namespace App\Services\Business\WorkOrder;

use App\Constants\StoragePaths;
use App\Enums\WorkOrderStatus;
use App\Models\Business\WorkOrder\WorkOrder;
use App\Models\Business\WorkOrder\WorkOrderAssignment;
use App\Models\Business\Customer;
use App\Models\Business\Templates;
use App\Exceptions\FileUpload\FileUploadException;
use App\Exceptions\FileUpload\S3ConfigurationException;
use App\Services\Business\FileUploadService;
use App\Services\Business\ChecklistService;
use App\Helpers\FileHelper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use App\Models\Business\WorkOrder\WorkOrderCompleteNotification;
use Illuminate\Support\Facades\Storage;

class WorkOrderService
{
    protected FileUploadService $fileUploadService;
    protected ChecklistService $checklistService;
    protected WorkOrderSchedulingService $schedulingService;
    protected WorkOrderInstanceService $workOrderInstanceService;
    public function __construct(
        FileUploadService $fileUploadService,
        ChecklistService $checklistService,
        WorkOrderSchedulingService $schedulingService,
        WorkOrderInstanceService $workOrderInstanceService
    ) {
        $this->fileUploadService = $fileUploadService;
        $this->checklistService = $checklistService;
        $this->schedulingService = $schedulingService;
        $this->workOrderInstanceService = $workOrderInstanceService;
    }

    /**
     * Create a new work order
     */
    public function create(array $data): WorkOrder
    {
        try {
            DB::beginTransaction();

            $data = $this->prepareData($data);

            // Create work order
            $workOrder = WorkOrder::create($data);

            // Create checklist items
            if (isset($data['checklist_items'])) {
                $this->createChecklistItems($workOrder, $data['checklist_items']);
            }

            DB::commit();
            return $workOrder;
        } catch (S3ConfigurationException | FileUploadException $e) {
            DB::rollBack();
            Log::error('File upload error during work order creation', [
                'error' => $e->getMessage(),
                'file_path' => $e instanceof FileUploadException ? $e->filePath : null,
                'original_name' => $e instanceof FileUploadException ? $e->originalName : null,
                'data' => array_diff_key($data, ['photo' => null])
            ]);
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('Error creating work order', [
                'error' => $e->getMessage(),
                'data' => array_diff_key($data, ['photo' => null])
            ]);
            throw $e;
        }
    }

    /**
     * Update an existing work order
     */
    public function update(WorkOrder $workOrder, array $data): WorkOrder
    {
        try {
            DB::beginTransaction();

            // Handle photo upload or deletion
            if (isset($data['delete_photo']) && $data['delete_photo'] === '1' && !isset($data['photo'])) {
                $this->handlePhoto($workOrder, null, true);
                unset($data['photo']);
            } elseif (isset($data['photo']) && $data['photo'] instanceof UploadedFile) {
                $this->handlePhoto($workOrder, $data['photo']);
                unset($data['photo']);
            }

            $data = $this->prepareData($data);

            // Check if scheduling information has changed (after data normalization)
            $schedulingChanged = $this->schedulingService->hasSchedulingInformationChanged($workOrder, $data);

            // If scheduling information changed, unassign upcoming jobs
            // If marked as inactive, update related records
            if ($schedulingChanged || (isset($data['is_active']) && !$data['is_active'])) {
                $this->schedulingService->unassignUpcomingJobs($workOrder);
            }

            // Update work order
            $workOrder->update($data);

            // Update checklist items
            if (isset($data['checklist_items'])) {
                $workOrder->checklist()->where('instance_id', null)->delete();
                $this->createChecklistItems($workOrder, $data['checklist_items']);
            }

            DB::commit();
            return $workOrder;
        } catch (S3ConfigurationException | FileUploadException $e) {
            DB::rollBack();
            Log::error('File upload error during work order update', [
                'work_order_id' => $workOrder->id,
                'error' => $e->getMessage(),
                'file_path' => $e instanceof FileUploadException ? $e->filePath : null,
                'original_name' => $e instanceof FileUploadException ? $e->originalName : null,
                'data' => array_diff_key($data, ['photo' => null])
            ]);
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('Error updating work order', [
                'work_order_id' => $workOrder->id,
                'error' => $e->getMessage(),
                'data' => array_diff_key($data, ['photo' => null])
            ]);
            throw $e;
        }
    }

    /**
     * Delete a work order
     */
    public function delete(WorkOrder $workOrder): bool
    {
        try {
            DB::beginTransaction();

            // Delete photo if exists
            if ($workOrder->photo) {
                try {
                    $this->fileUploadService->deleteFile(StoragePaths::WORK_ORDER_IMAGES . $workOrder->photo, 's3');
                    $this->fileUploadService->deleteFile(StoragePaths::WORK_ORDER_THUMBNAIL_IMAGES . $workOrder->photo, 's3');
                } catch (FileUploadException $e) {
                    // Log but continue with deletion if file removal fails
                    Log::warning('Failed to delete work order photo', [
                        'work_order_id' => $workOrder->id,
                        'photo_path' => $workOrder->photo,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // Delete checklist items
            $workOrder->checklist()->where('instance_id', null)->delete();

            // Delete work order
            $workOrder->delete();

            DB::commit();
            return true;
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('Error deleting work order', [
                'work_order_id' => $workOrder->id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Get work orders for the current business
     */
    public function getWorkOrders(array $filters = []): LengthAwarePaginator
    {
        $query = WorkOrder::where('business_id', auth()->guard('business')->user()->business_id)
            ->workOrders()
            ->with(['customer', 'template']);

        // Apply filters
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['customer_id'])) {
            $query->where('customer_id', $filters['customer_id']);
        }

        if (isset($filters['template_id'])) {
            $query->where('template_id', $filters['template_id']);
        }

        if (isset($filters['date_from'])) {
            $query->where('preferred_start_date', '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $query->where('preferred_start_date', '<=', $filters['date_to']);
        }

        // Filter by type (WO or MO)
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $query->latest()->paginate(10);
    }

}
