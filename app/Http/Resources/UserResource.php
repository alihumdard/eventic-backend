<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'locale' => $this->locale,
            'avatar_url' => $this->avatarUrl(),
            'unread_notifications' => $this->unreadNotifications()->count(),
            'role' => $this->role?->value,
            'status' => $this->status,
            'email_verified' => (bool) $this->email_verified_at,
            'organizer' => $this->whenLoaded('organizer', fn () => $this->organizer ? [
                'id' => $this->organizer->id,
                'name' => $this->organizer->name,
                'status' => $this->organizer->status,
            ] : null),
        ];
    }
}
