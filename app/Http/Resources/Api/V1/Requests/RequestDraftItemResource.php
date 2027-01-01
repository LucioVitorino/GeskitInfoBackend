<?php

namespace App\Http\Resources\Api\V1\Requests;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequestDraftItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'equipment_id' => $this->equipment_id,
            'equipment' => $this->whenLoaded('equipment', fn () => [
                'id' => $this->equipment->getKey(),
                'code' => $this->equipment->code,
                'name' => $this->equipment->name,
                'status' => $this->equipment->status,
            ]),
        ];
    }
}
