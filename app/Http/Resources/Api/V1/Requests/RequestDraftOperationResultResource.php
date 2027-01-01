<?php

namespace App\Http\Resources\Api\V1\Requests;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequestDraftOperationResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'operation_id' => $this->whenLoaded(
                'operation',
                fn () => $this->operation->operation_id
            ),
            'sequence_number' => $this->whenLoaded(
                'operation',
                fn () => $this->operation->sequence_number
            ),
            'status' => $this->status,
            'result_code' => $this->result_code,
            'response_body' => $this->response_body,
            'processed_at' => $this->processed_at,
        ];
    }
}
