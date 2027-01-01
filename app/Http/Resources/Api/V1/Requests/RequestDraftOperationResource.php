<?php

namespace App\Http\Resources\Api\V1\Requests;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequestDraftOperationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'operation_id' => $this->operation_id,
            'sequence_number' => $this->sequence_number,
            'operation_type' => $this->operation_type,
            'equipment_id' => $this->equipment_id,
            'received_at' => $this->received_at,
            'result' => $this->whenLoaded(
                'result',
                fn () => new RequestDraftOperationResultResource($this->result)
            ),
        ];
    }
}
