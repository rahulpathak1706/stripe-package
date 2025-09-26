<?php

namespace Rsp\StripeSubscriptionManager\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PlanResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'stripe_plan_id' => $this->stripe_plan_id,
            'type' => $this->type,
            'amount' => $this->amount,
            'formatted_amount' => $this->formatted_amount,
            'currency' => strtoupper($this->currency),
            'interval' => $this->interval,
            'is_active' => $this->is_active,
            'is_subscription' => $this->isSubscription(),
            'is_payment' => $this->isPayment(),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
