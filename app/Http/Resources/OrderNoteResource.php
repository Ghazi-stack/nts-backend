<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderNoteResource extends JsonResource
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
            'note' => $this->note,
            'user' => $this->user
                ? [
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                ]
                : [
                    'name' => trim(optional($this->order)->first_name . ' ' . optional($this->order)->last_name),
                    'email' => optional($this->order)->email,
                ],
            'created_at' => $this->created_at->toDateTimeString(),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($this->created_at, $this->store_id ?? null),
        ];
    }
}
