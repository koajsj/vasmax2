<?php

namespace App\Observers;

use App\Models\Plan;
use App\Services\TrafficResetService;

class PlanObserver
{
    public function updated(Plan $plan): void
    {
        if (!$plan->isDirty('reset_traffic_method')) {
            return;
        }
        app(TrafficResetService::class)->reschedulePlan(
            $plan,
            $plan->reset_traffic_method ?? TrafficResetService::systemResetMethod()
        );
    }
}

