<?php

namespace Rsp\StripeSubscriptionManager\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreatePlanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Add your authorization logic here
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'type' => 'required|in:subscription,payment',
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'sometimes|string|size:3',
            'interval' => 'required_if:type,subscription|nullable|in:day,week,month,year',
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Plan name is required.',
            'type.required' => 'Plan type is required.',
            'type.in' => 'Plan type must be either subscription or payment.',
            'amount.required' => 'Amount is required.',
            'amount.numeric' => 'Amount must be a valid number.',
            'amount.min' => 'Amount must be at least 0.01.',
            'currency.size' => 'Currency must be exactly 3 characters.',
            'interval.required_if' => 'Interval is required for subscription plans.',
            'interval.in' => 'Interval must be one of: day, week, month, year.',
        ];
    }
}
