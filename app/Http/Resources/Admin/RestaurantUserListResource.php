<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RestaurantUserListResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'schoolclass' => $this->schoolclass,
            'phone' => $this->phone,
            'import116_id' => $this->import116_id ? (int) $this->import116_id : null,
            'origin_labels' => $this->whenNotNull($this->origin_labels),
            'has_sepa' => (bool) $this->sepa_at,
            'is_active' => (bool) $this->is_active,
            'is_confirmed' => (bool) $this->confirmed_at,
            'is_restaurant_confirmed' => (bool) $this->restaurant_confirmed_at,
            'restaurant_request_date' => $this->when($this->roles->contains('name', 'lunch_candidate'), fn () => $this->restaurant_requested_at?->format('d.m.Y')),
            'is_verified' => (bool) $this->email_verified_at,
            'roles' => $this->roles->whereIn('name', ['lunch_candidate', 'lunch_user'])->sortBy('name')->pluck('name')->values(),
        ];
    }
}
