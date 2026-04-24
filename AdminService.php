<?php

namespace App\Services\Business;

use App\Enums\WorkOrderStatus;
use App\Mail\Business\WelcomeTechnicianMail;
use App\Models\Business\Technician\Technician;
use App\Models\Business\Technician\TechnicianSkill;
use App\Models\Business\WorkOrder\WorkOrder;
use App\Models\Business\WorkOrder\WorkOrderAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;

class TechnicianService
{
    /**
     * Store a new technician.
     *
     * @param  array  $data  Validated technician data
     *
     * @throws \Exception
     */
    public function store(array $data): Technician
    {
        return DB::transaction(function () use ($data) {

            $business = Auth::guard('business')->user()->business;

            // Generate unique technician ID
            $technicianId = $this->generateTechnicianId();
            $password = Str::random(10);
            $data['password'] = Hash::make($password);
            $data['isd_code'] = $business->country->isd_code ?? config('app.isd_code');

            // Add business ID and technician ID to data
            $data['staff_id'] = $technicianId;

            if (isset($data['working_days'])) {
                foreach ($data['working_days'] as $day) {
                    $workingDays[$day] = in_array($day, $data['working_days']);
                }
                $data['working_days'] = $workingDays;
            }

            // Create the technician
            $technician = $business->technicians()->create($data);
            if ($technician) {
                $skill_type = explode(',', $data['skill_type']);
                unset($data['skill_type']);
                foreach ($skill_type as $skill) {
                    TechnicianSkill::create([
                        'technician_id' => $technician->id,
                        'skill_type_id' => $skill,
                    ]);
                }
            }

            // Send welcome email to technician
            try {
                Mail::to($technician->email)->send(new WelcomeTechnicianMail($technician, $password));
                Log::info('Welcome email sent successfully to technician: ' . $technician->email);
            } catch (\Exception $e) {
                Log::error('Failed to send welcome email to technician: ' . $technician->email . ' - ' . $e->getMessage());
                // Don't throw the exception as the technician was created successfully
                // The email failure shouldn't prevent the technician creation
            }

            return $technician;
        });
    }

    /**
     * Update an existing technician.
     *
     * @param  Technician  $technician
     * @param  array  $data  Validated technician data
     * @return bool
     * @throws \Exception
     */
    /**
     * Prepare data for update
     */
    private function prepareUpdateData(array $data): array
    {
        $preparedData = $data;

        // Process working days if provided
        if (isset($preparedData['working_days'])) {
            $preparedData = $this->processWorkingDays($preparedData);
        }

        // Ensure status is an integer
        if (isset($preparedData['status'])) {
            $preparedData['status'] = (int) $preparedData['status'];
        }

        return $preparedData;
    }

    /**
     * Update technician record and related data
     */
    private function performUpdate(Technician $technician, array $data): bool
    {
        // Update technician basic info
        $updateResult = $technician->update($data);

        // Invalidate technician tokens if status is 0
        if (!$data['status']) {
            $this->invalidateTechnicianTokens($technician);
        }

        // Update skills if provided
        if (isset($data['skill_type'])) {
            $this->updateTechnicianSkills($technician, $data['skill_type']);
        }

        return $updateResult;
    }

    /**
     * Update an existing technician.
     *
     * @param  Technician  $technician
     * @param  array  $data  Validated technician data
     * @return bool
     * @throws \Exception
     */
    public function update(Technician $technician, array $data): bool
    {
        return DB::transaction(function () use ($technician, $data) {
            try {
                $preparedData = $this->prepareUpdateData($data);
                return $this->performUpdate($technician, $preparedData);
            } catch (\Exception $e) {
                Log::error('Error updating technician: ' . $e->getMessage());
                throw $e;
            }
        });
    }

    /**
     * Update technician with confirmation and handle future job impact.
     *
     * @param  Technician  $technician
     * @param  array  $data  Validated technician data with confirmation
     * @return bool
     * @throws \Exception
     */
    /**
     * Process working days data
     */
    private function processWorkingDays(array $data): array
    {
        if (!isset($data['working_days'])) {
            return $data;
        }

        $workingDays = [];
        foreach ($data['working_days'] as $day) {
            $workingDays[$day] = in_array($day, $data['working_days']);
        }
        $data['working_days'] = $workingDays;

        return $data;
    }

    /**
     * Update technician skills
     */
    private function updateTechnicianSkills(Technician $technician, string $skillTypes): void
    {
        $newSkillTypes = array_map('intval', explode(',', $skillTypes));
        $existingSkillTypes = $technician->skills()->pluck('skill_type_id')->toArray();

        $skillsToRemove = array_diff($existingSkillTypes, $newSkillTypes);
        $skillsToAdd = array_diff($newSkillTypes, $existingSkillTypes);

        if (!empty($skillsToRemove)) {
            TechnicianSkill::where('technician_id', $technician->id)
                ->whereIn('skill_type_id', $skillsToRemove)
                ->delete();
        }

        foreach ($skillsToAdd as $skillId) {
            TechnicianSkill::create([
                'technician_id' => $technician->id,
                'skill_type_id' => $skillId,
            ]);
        }
    }

    /**
     * Check if technician availability has changed
     */
    private function hasAvailabilityChanged(bool $originalStatus, array $originalWorkingDays, array $data): bool
    {
        return ($data['confirmed'] ?? false) &&
            ($originalStatus !== ($data['status'] ?? $originalStatus) ||
                $originalWorkingDays !== ($data['working_days'] ?? $originalWorkingDays));
    }

    /**
     * Update an existing technician with confirmation.
     */
    public function updateWithConfirmation(Technician $technician, array $data): bool
    {
        return DB::transaction(function () use ($technician, $data) {
            try {
                $originalStatus = $technician->status;
                $originalWorkingDays = $technician->working_days;

                // Process and validate data
                $data = $this->processWorkingDays($data);
                if (isset($data['status'])) {
                    $data['status'] = (int) $data['status'];
                }

                // Invalidate technician tokens if status is 0
                if (!$data['status']) {
                    $this->invalidateTechnicianTokens($technician);
                }

                // Update technician and skills
                $updateResult = $technician->update($data);

                if (isset($data['skill_type'])) {
                    $this->updateTechnicianSkills($technician, $data['skill_type']);
                }

                // Handle availability changes
                if ($this->hasAvailabilityChanged($originalStatus, $originalWorkingDays, $data)) {
                    $this->handleWorkingDaysChange($technician, $originalStatus, $originalWorkingDays, $data);
                }

                return $updateResult;
            } catch (\Exception $e) {
                Log::error('Error updating technician with confirmation: ' . $e->getMessage());
                throw $e;
            }
        });
    }

    /**
     * Handle future job impact when technician status or working days change.
     *
     * @param  Technician  $technician
     * @param  bool  $originalStatus
     * @param  array  $originalWorkingDays
     * @param  array  $newData
     * @return void
     */
    private function handleWorkingDaysChange(Technician $technician, bool $originalStatus, array $originalWorkingDays, array $newData): void
    {
        $newStatus = $newData['status'] ?? $originalStatus;
        $newWorkingDays = $newData['working_days'] ?? $originalWorkingDays;

        // Normalize working days arrays before comparison to avoid false negatives
        $normalizedOriginal = $this->normalizeWorkingDaysArray($originalWorkingDays);
        $normalizedNew = $this->normalizeWorkingDaysArray($newWorkingDays);

        // Remove technician from all upcoming jobs if made inactive OR working days changed
        if (($originalStatus && !$newStatus) || $normalizedOriginal !== $normalizedNew) {
            $this->removeTechnicianFromAssignedJobs($technician);
        }
    }

    /**
     * Remove technician from all assigned jobs (except completed/in-progress).
     *
     * @param  Technician  $technician
     * @return void
     */
    private function removeTechnicianFromAssignedJobs(Technician $technician): void
    {
        // Use bulk update for better performance instead of individual updates
        // Note: no date filter per requirement to unassign all assigned jobs
        $affectedJobs = WorkOrder::where('technician_id', $technician->id)
            ->whereNotIn('status', [WorkOrderStatus::COMPLETED->value, WorkOrderStatus::IN_PROGRESS->value])
            ->update(['technician_id' => null]);

        // Remove all reassigned instances/windows for this work order across technicians,
        // preserving Completed and In-Progress instances
        WorkOrderAssignment::unassignReassignmentsPreservingProgress($technician->id);

        if ($affectedJobs > 0) {
            Log::info("Removed technician {$technician->id} from {$affectedJobs} assigned jobs due to status/working day change");
        }
    }

    /**
     * Normalize a working days array to ensure all days are present with boolean values.
     *
     * @param array $workingDays
     * @return array
     */
    /**
     * List of all valid working days
     */
    private const WORKING_DAYS = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday'
    ];

    /**
     * Convert a list of days to an associative array with boolean values
     */
    private function normalizeListOfDays(array $selectedDays): array
    {
        return array_combine(
            self::WORKING_DAYS,
            array_map(
                fn (string $day) => in_array($day, $selectedDays, true),
                self::WORKING_DAYS
            )
        );
    }

    /**
     * Ensure associative array has all days with boolean values
     */
    private function normalizeAssociativeArray(array $workingDays): array
    {
        return array_combine(
            self::WORKING_DAYS,
            array_map(
                fn (string $day) => (bool)($workingDays[$day] ?? false),
                self::WORKING_DAYS
            )
        );
    }

    /**
     * Normalize a working days array to ensure all days are present with boolean values
     */
    private function normalizeWorkingDaysArray(array $workingDays): array
    {
        return array_is_list($workingDays)
            ? $this->normalizeListOfDays($workingDays)
            : $this->normalizeAssociativeArray($workingDays);
    }

    /**
     * Get future jobs for a technician.
     *
     * @param  Technician  $technician
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getFutureJobs(Technician $technician): \Illuminate\Database\Eloquent\Collection
    {
        return WorkOrder::where('technician_id', $technician->id)
            ->where('preferred_start_date', '>=', now()->toDateString())
            ->whereNotIn('status', [WorkOrderStatus::COMPLETED->value, WorkOrderStatus::IN_PROGRESS->value])
            ->get();
    }

    /**
     * Delete a technician.
     *
     * @throws \Exception
     */
    public function destroy(Technician $technician): bool
    {
        try {
            return $technician->delete();
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            throw $e;
        }
    }

    /**
     * Generate a unique technician ID.
     */
    private function generateTechnicianId(): string
    {
        return DB::transaction(function () {
            // Get the latest technician ID with a lock
            $latestTechnician = Technician::withTrashed()
                ->lockForUpdate()
                ->orderBy('id', 'desc')
                ->first();

            // Extract the number from the latest technician ID or start from 0
            $lastNumber = $latestTechnician ? intval($latestTechnician->id) : 0;

            // Generate new technician ID
            return 'STAFF' . str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        });
    }

    /**
     * Invalidate technician tokens
     */
    private function invalidateTechnicianTokens(Technician $technician): void
    {
        $technician->tokens()->delete();
        $technician->refresh_token = null;
        $technician->refresh_token_expires_at = null;
        $technician->save();
    }
}
