<?php

namespace App\Http\Resources\Api\V1\Requests;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequestDraftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'last_activity_at' => $this->last_activity_at,
            'last_processed_operation_sequence' =>
                $this->last_processed_operation_sequence,
            'items' => RequestDraftItemResource::collection(
                $this->whenLoaded('items')
            ),
        ];
    }
}
