<?php

namespace App\Http\Resources\Api\V1\Requests;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubmittedRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'created_at' => $this->created_at,
            'items' => SubmittedRequestItemResource::collection(
                $this->items
            ),
            'code' => [
                'public_code' => $this->code->public_code,
                'issued_at' => $this->code->issued_at,
            ],
        ];
    }
}
