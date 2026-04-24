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

    /**
     * Handle photo upload for work order
     *
     * @throws FileUploadException|S3ConfigurationException
     */
    public function handlePhoto(WorkOrder $workOrder, ?UploadedFile $photo, bool $deletePhoto = false): void
    {
        // Get the current photo path
        $oldPhoto = $workOrder->getRawOriginal('photo');

        // Handle photo deletion
        if ($deletePhoto) {
            if ($oldPhoto) {
                // Delete the file from S3
                FileHelper::deleteFile(StoragePaths::WORK_ORDER_IMAGES . $oldPhoto, 's3');
                FileHelper::deleteFile(StoragePaths::WORK_ORDER_THUMBNAIL_IMAGES . $oldPhoto, 's3');
            }
            $workOrder->photo = null;
            $workOrder->save();
            return;
        }

        // Handle new photo upload
        if ($photo) {
            $workOrder->photo = FileHelper::uploadFileWithThumbnailToS3($photo, StoragePaths::WORK_ORDER_IMAGES, StoragePaths::WORK_ORDER_THUMBNAIL_IMAGES, 48, 48, $oldPhoto);
            $workOrder->save();
        }
    }

    /**
     * Validate checklist items for duplicates
     */
    public function validateChecklistItems(array $items): bool
    {
        $taskTexts = array_map(fn ($item) => strtolower(trim($item['item_text'])), $items);
        $duplicates = array_diff_assoc($taskTexts, array_unique($taskTexts));

        return empty($duplicates);
    }

    /**
     * Create checklist items for a work order
     */
    protected function createChecklistItems(WorkOrder $workOrder, array $items): void
    {
        // Check for duplicate tasks
        $taskTexts = array_map(fn ($item) => strtolower(trim($item['item_text'])), $items);
        $duplicates = array_diff_assoc($taskTexts, array_unique($taskTexts));

        if (!empty($duplicates)) {
            throw new \InvalidArgumentException('Task already added');
        }

        foreach ($items as $item) {
            $workOrder->checklist()->create([
                'description' => trim($item['item_text']),
                'is_completed' => false,
                'is_visible' => isset($item['is_visible']) && $item['is_visible'] === 'on',
                'is_custom' => (bool)$item['is_custom'],
                'is_default' => (bool)$item['is_default'],
                'sort_order' => (int)$item['sort_order'],
                'business_id' => auth()->guard('business')->user()->business_id
            ]);
        }
    }

    /**
     * Get active customers for the current business
     */
    public function getActiveCustomers(): Collection
    {
        return Customer::where('business_id', auth()->guard('business')->user()->business_id)
            ->where('status', 1)
            ->get();
    }

    /**
     * Get templates for the current business
     */
    public function getBusinessTemplates(): Collection
    {
        return Templates::where('business_id', auth()->guard('business')->user()->business_id)
            ->where('is_active', true)
            ->where('type', WorkOrder::TYPE_WORK_ORDER)
            ->get();
    }

    /**
     * Get template details with checklist items
     */
    public function getTemplateWithChecklist(int $templateId): array|null
    {
        $template = Templates::findOrFail($templateId);
        $items = $this->checklistService->getDefaultItems($templateId);

        return [
            'template' => $template->only(['id', 'name']),
            'items' => $items,
        ];
    }

    /**
     * Authorize work order access and validate type
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function authorizeWorkOrder(WorkOrder $workOrder, bool $checkInProgress = true): void
    {
        // Ensure the work order belongs to the current business
        if ($workOrder->business_id !== auth()->guard('business')->user()->business_id) {
            abort(403, 'Unauthorized action.');
        }

        // Ensure the work order is a work order type
        if ($workOrder->type !== WorkOrder::TYPE_WORK_ORDER) {
            abort(403, 'Invalid work order type.');
        }

        // Check if work order is in progress - prevent editing if required
        if ($checkInProgress && $workOrder->isInProgress()) {
            throw new \Illuminate\Auth\Access\AuthorizationException(__('business.work_orders.messages.cannot_edit_in_progress'));
        }
    }

    /**
     * Authorize work order access and validate type
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function authorizeWorkOrderAssignment(WorkOrderAssignment $workOrderAssignment, bool $checkInProgress = true): void
    {
        // Ensure the work order belongs to the current business
        if ($workOrderAssignment->work_order->business_id !== auth()->guard('business')->user()->business_id) {
            abort(403, 'Unauthorized action.');
        }

        // Ensure the work order is a work order type
        if ($workOrderAssignment->work_order->type !== WorkOrder::TYPE_WORK_ORDER) {
            abort(403, 'Invalid work order type.');
        }

        // Check if work order is in progress - prevent editing if required
        if ($checkInProgress && $workOrderAssignment->work_order->isInProgress()) {
            throw new \Illuminate\Auth\Access\AuthorizationException(__('business.work_orders.messages.cannot_edit_in_progress'));
        }
    }

    protected function prepareData(array $data): array
    {
        // Set business ID and status for new work orders
        if (!isset($data['business_id'])) {
            $data['business_id'] = auth()->guard('business')->user()->business_id;
            $data['status'] = WorkOrderStatus::PENDING->value;
            $data['is_active'] = $data['is_active'] ?? true;
            // Set type to WO by default (for regular work orders)
            $data['type'] = $data['type'] ?? WorkOrder::TYPE_WORK_ORDER;
        }

        // Trim input fields
        $fieldsToTrim = ['name', 'description', 'additional_task'];
        foreach ($fieldsToTrim as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }

        // Handle photo upload for new work orders
        if (isset($data['photo']) && $data['photo'] instanceof UploadedFile) {
            try {
                $path = trim(StoragePaths::WORK_ORDER_IMAGES, '/');
                $thumbnailPath = trim(StoragePaths::WORK_ORDER_THUMBNAIL_IMAGES, '/');
                $data['photo'] = FileHelper::uploadFileWithThumbnailToS3($data['photo'], $path, $thumbnailPath, 48, 48);
            } catch (S3ConfigurationException | FileUploadException $e) {
                unset($data['photo']);
            }
        }

        // Handle time value
        if (isset($data['preferred_start_time'])) {
            $timeValue = is_array($data['preferred_start_time'])
                ? ($data['preferred_start_time'][0] ?? null)
                : $data['preferred_start_time'];

            $data['preferred_start_time'] = $timeValue;
        }

        // If toggled to non-recurring, clear recurrence fields defensively
        if (isset($data['is_recurring']) && (!$data['is_recurring'] || $data['is_recurring'] === false || $data['is_recurring'] === '0')) {
            $data['recurrence_rule'] = null;
            $data['frequency'] = null;
            $data['repeat_after'] = null;
            $data['selected_days'] = null;
            $data['end_date'] = null;
            $data['monthly_day_type'] = null;
            $data['monthly_day_of_week'] = null;
            $data['effective_until'] = null;
        }

        return $data;
    }

    /**
     * Get completed jobs notification images
     * @param WorkOrderCompleteNotification $completedNotification
     * @param int $workOrderId
     * @return array
     */
    public function getCompletedJobsNotificationImages(WorkOrderCompleteNotification $completedNotification, int $workOrderId): array
    {
        $customerImage1 = null;
        $customerImage2 = null;
        $customerImage1Thumb = null;
        $customerImage2Thumb = null;

        $path = WorkOrderCompleteNotification::PATH . $workOrderId;
        $thumbnailPath = WorkOrderCompleteNotification::PATH . $workOrderId . '/thumbnail';

        if ($completedNotification?->customer_image_1) {
            $customerImage1 = Storage::disk(config('filesystems.default'))->url($path . '/' . $completedNotification->customer_image_1);
            $customerImage1Thumb = Storage::disk(config('filesystems.default'))->url($thumbnailPath . '/' . $completedNotification->customer_image_1);
        }

        if ($completedNotification?->customer_image_2) {
            $customerImage2 = Storage::disk(config('filesystems.default'))->url($path . '/' . $completedNotification->customer_image_2);
            $customerImage2Thumb = Storage::disk(config('filesystems.default'))->url($thumbnailPath . '/' . $completedNotification->customer_image_2);
        }

        return [
            'customerImage1' => $customerImage1,
            'customerImage2' => $customerImage2,
            'customerImage1Thumb' => $customerImage1Thumb,
            'customerImage2Thumb' => $customerImage2Thumb
        ];
    }

    /**
     * Cancel a job
     *
     * @param int $job_id
     * @param int $instanceId
     * @param string $dateTime
     * @return bool
     */
    public function cancelJob(int $job_id, int $instanceId, string $dateTime): bool
    {
        $result = false;
        $job = WorkOrder::findOrFail($job_id);

        if ($job->is_recurring) {
            $result = $this->workOrderInstanceService->cancelInstance($job, $instanceId, $dateTime);
        } else {
            $job->is_active = false;
            $job->status = WorkOrderStatus::CANCELLED;
            $job->save();
            $result = $job->save();
        }

        return $result;
    }
}
