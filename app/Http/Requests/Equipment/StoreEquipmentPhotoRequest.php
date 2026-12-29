<?php

namespace App\Http\Requests\Equipment;

use Illuminate\Foundation\Http\FormRequest;

class StoreEquipmentPhotoRequest extends FormRequest
{
    /**
     * Autorizar a recepção do pedido.
     *
     * As permissões serão tratadas no Sprint de segurança.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Regras de validação da fotografia.
     */
    public function rules(): array
    {
        return [
            'photo' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
        ];
    }

    /**
     * Mensagens de validação.
     */
    public function messages(): array
    {
        return [
            'photo.required' => 'É obrigatório enviar uma fotografia.',
            'photo.image' => 'O ficheiro enviado deve ser uma imagem.',
            'photo.mimes' => 'A fotografia deve estar no formato JPEG, PNG ou WebP.',
            'photo.max' => 'A fotografia não pode ultrapassar 5 MB.',
        ];
    }

    /**
     * Nomes dos atributos apresentados nas mensagens.
     */
    public function attributes(): array
    {
        return [
            'photo' => 'fotografia',
        ];
    }
}
