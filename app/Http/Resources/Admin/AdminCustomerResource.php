<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCustomerResource extends JsonResource
{
    // The figures (orders_count, total_ordered, last_order_at) are added by the controller's query
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'email'         => $this->email,
            'phone'         => $this->phone,
            'language'      => $this->language,
            'is_active'     => (bool) $this->is_active,
            'created_at'    => $this->created_at,
            // Every order of this customer
            'orders_count'  => (int) ($this->orders_count ?? 0),
            // The money value of their orders, without cancelled and returned ones
            'total_ordered' => round((float) ($this->total_ordered ?? 0), 2),
            'last_order_at' => $this->last_order_at,
        ];
    }
}
