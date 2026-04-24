<?php

namespace App\Services\Business;

use App\Exceptions\PriceException;
use App\Models\Business\Order;
use App\Models\Shared\Price;
use App\Models\Shared\Setting;
use Exception;
use App\Exceptions\OrderException;
use Illuminate\Support\Facades\Auth;

/**
 * Pricing Service
 *
 * Handles all pricing-related operations for business subscriptions.
 *
 * @property-read \App\Models\Business\User $user
 * @property-read \App\Models\Business\Business $business
 */
class PricingService
{
    private const ADMIN = 'admin';
    private const TECHNICIAN = 'technician';

    /**
     * Constructor.
     *
     */
    public function __construct()
    {
        $this->initializeProperties();
    }

    /**
     * Initialize service properties
     */
    private function initializeProperties(): void
    {
        $this->user = Auth::guard('business')->user();
        $this->business = $this->user?->business;
    }

    /**
     * Get the prices for the given interval.
     *
     * @param  string  $interval
     * @return array
     */
    public function getPrices(string|null $interval = null): array
    {
        return Price::where('status', true)
            ->when($interval, function ($query, $interval) {
                return $query->where('interval', $interval);
            })
            ->get()
            ->groupBy('interval')
            ->map(function ($typeGroup) {
                return $typeGroup->groupBy('type')->map(function ($intervalGroup) {
                    $item = $intervalGroup->first();

                    return [
                        'price' => $item->price,
                        'price_id' => $item->price_id,
                        'label' => $item->label,
                        'interval' => $item->interval,
                    ];
                })->toArray();
            })
            ->filter(function ($types) {
                return isset($types['admin'], $types['technician']);
            })
            ->toArray();
    }

    /**
     * Get active prices for both product types
     */
    public function getActivePrices()
    {
        return Price::whereIn('type', [self::ADMIN, self::TECHNICIAN])
            ->where('status', true)
            ->whereNotNull('price_id')
            ->where('price_id', '!=', '')
            ->where('interval', Price::MONTHLY)
            ->get();
    }

    /**
     * Check the pricing configuration.
     *
     * @return Setting The pricing configuration
     *
     * @throws \App\Exceptions\PriceException
     */
    public function checkPricing()
    {
        $setting = Setting::first();

        if (! $setting || ! $setting->admin_product_id || ! $setting->technician_product_id) {
            return false;
        }

        return $setting;
    }

    /**
     * Calculate subscription pricing for different periods.
     *
     * @throws Exception
     */
    public function subscriptionIntervalPricing(string $payment_uuid): array
    {
        $orderData = Order::where('payment_uuid', $payment_uuid)
            ->where('status', Order::STATUS_PENDING)
            ->where('business_id', Auth::guard('business')->user()->business->id)
            ->first();

        if (! $orderData) {
            throw new OrderException(trans('payments.invalid_payment_session'));
        }

        $setting = $this->checkPricing();
        if (! $setting) {
            throw new PriceException(trans('payments.pricing_not_set'));
        }

        $pricing = $this->getPrices();

        $halfYearlyDiscount = $setting->discount_half_yearly ?? 0;
        $yearlyDiscount = $setting->discount_yearly ?? 0;

        foreach ($pricing as $interval => $prices) {

            $subTotal = $prices['admin']['price'] * $orderData->num_admin + $prices['technician']['price'] * $orderData->num_technician;

            $pricingData[$interval]['interval'] = $prices['admin']['interval'];
            $pricingData[$interval]['label'] = $prices['admin']['label'];
            $pricingData[$interval]['price'] = $subTotal;

            if ($interval == Price::MONTHLY) {
                $pricingData[$interval]['discount'] = 0;
            } elseif ($interval == Price::HALF_YEARLY) {
                $pricingData[$interval]['discount'] = $halfYearlyDiscount;
            } elseif ($interval == Price::YEARLY) {
                $pricingData[$interval]['discount'] = $yearlyDiscount;
            }
        }

        uasort($pricingData, function ($a, $b) {
            return $a['price'] <=> $b['price'];
        });

        return [
            'pricing' => $pricingData,
            'team_data' => $orderData,
        ];
    }
}
