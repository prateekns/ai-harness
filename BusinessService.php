<?php

namespace App\Services\Business;

use App\Actions\Business\BusinessOnboarding;
use App\Mail\Business\BusinessSubAdminWelcomeMail;
use App\Models\Business\Business;
use App\Models\Business\BusinessUser;
use App\Models\Shared\MassMessage;
use App\Models\Business\Technician\Technician;
use App\Models\Business\WorkOrder\WorkOrder;
use App\Models\Shared\Setting;
use App\Models\Business\Customer;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Contracts\Auth\Factory as AuthManager;


/**
 * class BusinessService
 */
class BusinessService
{
    public const MIN_TEAM_QTY = 1;

    private $business;

    public function __construct(
        private readonly BusinessOnboarding $businessOnboarding,
        private readonly AuthManager $auth
    ) {
        $this->business = Auth::guard('business')->user()?->business;
    }

    /**
     * Check if a business needs to complete onboarding (subscription setup).
     */
    public function needsOnboarding(?BusinessUser $user = null): bool
    {
        if (! $user) {
            $business = $this->auth->guard('business')->user()->business;
            if (! $business) {
                return false;
            }
        }

        return ! $business->onboarding_completed;
    }

    /**
     * Store business onboarding data
     *
     * @throws Exception
     */
    public function storeOnboardingData(array $data): Business
    {
        $businessUser = Auth::guard('business')->user();

        return $this->businessOnboarding->handle($businessUser, $data);
    }

    /**
     * Check if the trial period is active for the current business.
     */
    public function isTrialActive(): bool
    {
        $user = Auth::guard('business')->user();
        $business = $user->business;
        if (! $business->trial_end_at) {
            return false;
        }
        return $business->trial_end_at && $business->trial_end_at->isFuture();
    }

    /**
     * Get the number of days remaining in the trial period.
     */
    public function trialEndsIn(): int|null
    {
        if (!$this->isTrialActive()) {
            return null;
        }
        $user = Auth::guard('business')->user();
        $business = $user->business;
        return Carbon::now()->diffInDays($business->trial_end_at);
    }

    /**
     * Get the number of days remaining in the plan.
     */
    public function planEndsIn(): int|null
    {
        $user = Auth::guard('business')->user();
        $business = $user->business;
        if ($business->subscribed('default') && $business->subscription('default')->ends_at) {
            return Carbon::now()->diffInDays($business->subscription('default')->ends_at);
        }
        return null;
    }

    /**
     * Check if the plan is past due.
     */
    public function isPastDuePlan(): bool
    {
        return $this->business->subscription('default')?->pastDue() ?? false;
    }

    /**
     * Check if the business has an active subscription plan.
     */
    public function hasActivePlan(): bool
    {
        $user = Auth::guard('business')->user();
        $business = $user->business;
        return $this->isTrialActive() || $business->subscribed('default');
    }

    /**
     * Get the warning message for the current plan status.
     */
    public function getPlanWarningMessage(): ?string
    {
        $message = null;
        if ($this->isPastDuePlan()) {
            $message = __('business.past_due_plan');
        } elseif (!$this->hasActivePlan()) {
            $message = __('business.no_active_plan');
        } elseif ($this->isTechnicianLimitReached()) {
            $message = __('business.technician.limit_reached');
        }

        return $message;
    }

    /**
     * Check if the admin limit has been reached for the current business
     */
    public function isAdminLimitReached(): bool
    {
        $user = Auth::guard('business')->user();
        if (! $user || ! $user->business) {
            return true;
        }

        $business = $user->business;
        $adminCount = $business->subAdmins()->where('status', BusinessUser::STATUS_ACTIVE)->count();
        $subscribed = $business->subscribed('default');

        if ($subscribed) {
            $adminLimit = $business->num_admin;
        } elseif ($this->isTrialActive()) {
            $settings = Setting::first();
            $adminLimit = $settings?->trial_admin ?? config('app.trial_admin');
        } else {
            $adminLimit = 0;
        }

        return $adminCount >= $adminLimit;
    }

    /**
     * Check if the business has reached its technician limit.
     */
    public function isTechnicianLimitReached(): bool
    {
        $user = Auth::guard('business')->user();
        if (! $user || ! $user->business) {
            return true;
        }

        $business = $user->business;
        $technicianCount = $business->technicians()->where('status', Technician::ACTIVE_STATUS)->count();
        $subscribed = $business->subscribed('default');

        if ($subscribed) {
            $technicianLimit = $business->num_technician;
        } elseif ($this->isTrialActive()) {
            $settings = Setting::first();
            $technicianLimit = $settings?->trial_technician ?? config('app.trial_technician');
        } else {
            $technicianLimit = 0;
        }

        return $technicianCount >= $technicianLimit;
    }

    /**
     * Check the team size to display for the business
     * @param bool $isTrialActive
     * @param bool $isSubscribed
     * @param int $userCount
     * @return int
     */
    public function checkTeamSizeToDisplay(bool $isTrialActive, bool $isSubscribed, int $userCount): int
    {

        if ($isTrialActive) {
            return $userCount ?? self::MIN_TEAM_QTY;
        }

        $noUser = ($userCount == 0);

        if ((!$isTrialActive && $noUser) || (!$isSubscribed && $noUser) || $isSubscribed) {
            return self::MIN_TEAM_QTY;
        }

        return $userCount;
    }

    /**
     * Get business statistics for Business Dashboard
     */
    public function getBusinessDashboardData(): array
    {
        $totalCustomers = $this->business->clients()->where('status', Customer::STATUS_ACTIVE)->count();
        $totalTechnicians = $this->business->technicians()->where('status', Technician::ACTIVE_STATUS)->count();
        $totalSubAdmins = $this->business->subAdmins()->where('status', BusinessUser::STATUS_ACTIVE)->count();
        $totalJobs = $this->business->jobs()->where('is_active', WorkOrder::ACTIVE_STATUS)->count();

        $unassignedJobs = $this->business->unassignedJobs(true)->with('customer:id,first_name,last_name')->get();
        $unassignedJobsCount = $this->business->unassignedJobs()->count();
        $massMessages = MassMessage::latest()->first();

        return [
            'customers' => $totalCustomers,
            'technicians' => $totalTechnicians,
            'subadmins' => $totalSubAdmins,
            'totalJobs' => $totalJobs,
            'unassignedJobs' => $unassignedJobs,
            'unassignedJobsCount' => $unassignedJobsCount,
            'massMessages' => $massMessages,
            'adminName' => auth()->user()->adminName,
        ];
    }


    /**
     * Update business profile details
     *
     * @return Business
     */
    public function updateBusinessProfile(int $businessId, array $attributes)
    {
        $business = Business::findOrFail($businessId);
        $business->fill($attributes);
        $business->save();

        return $business;
    }

    /**
     * Handle business deletion
     */
    public function handleDeletion(Business $business): void
    {
        DB::transaction(function () use ($business) {
            $business->users()->update(['deleted_at' => now()]);
            $business->technicians()->update(['deleted_at' => now()]);
        });
    }

    /**
     * Create a new sub-admin for the business
     *
     * @param  array  $data  Sub-admin data (first_name, last_name, email)
     *
     * @throws \Exception
     */
    public function createSubAdmin(array $data): void
    {
        $password = Str::random(10);
        DB::transaction(function () use ($data, $password) {
            $businessUser = BusinessUser::create([
                'business_id' => Auth::guard('business')->user()->business_id,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'password' => Hash::make($password),
            ]);

            // Send welcome email to the sub-admin
            Mail::to($businessUser->email)
                ->send(new BusinessSubAdminWelcomeMail($businessUser, $password));
        });
    }

    /**
     * Update a sub-admin's details
     *
     * @param int $subAdminId
     * @param array $data
     * @return BusinessUser
     */
    public function updateSubAdmin(int $subAdminId, array $data): BusinessUser
    {
        $subAdmin = BusinessUser::findOrFail($subAdminId);
        $subAdmin->update([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'status' => $data['status'],
        ]);

        return $subAdmin;
    }
}
