<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlanService;
use Illuminate\Http\Request;

class PlanController extends Controller
{
    protected PlanService $planService;

    public function __construct(PlanService $planService)
    {
        $this->planService = $planService;
    }
    public function fetch(Request $request)
    {
        $user = User::find($request->user()->id);
        if ($request->input('id')) {
            $plan = Plan::where('id', $request->input('id'))->first();
            if (!$plan || !PlanService::isPlanRegionAllowed($plan, $user)) {
                return $this->fail([400, __('Subscription plan does not exist')]);
            }
            $prices = $this->planService->purchasePricesForUser($plan, $user);
            if ($prices === null) {
                return $this->fail([400, __('Subscription plan does not exist')]);
            }
            $plan->prices = $prices;
            return $this->success(PlanResource::make($plan));
        }

        $isTW = PlanService::isTWUser($user);
        $plans = $this->planService->getAvailablePlans()
            ->filter(function ($plan) use ($isTW) {
                return (int) $plan->tw === ($isTW ? 1 : 0);
            })
            ->values();
        return $this->success(PlanResource::collection($plans));
    }
}
