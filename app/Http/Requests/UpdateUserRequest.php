<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],

            'email' => [
                'sometimes',
                'required',
                'string',
                'email',
                'max:255',
                'regex:/^[A-Z0-9._%+-]+@isptec\.co\.ao$/i',
            ],
            'department_id' => [
    'sometimes',
    'required',
    'integer',
    Rule::exists('departments', 'id')
        ->where('status', 'ACTIVO'),
],
        ];
    }
}