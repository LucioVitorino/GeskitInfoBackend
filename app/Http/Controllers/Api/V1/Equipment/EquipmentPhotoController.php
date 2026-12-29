<?php

namespace App\Http\Controllers\Api\V1\Equipment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Equipment\StoreEquipmentPhotoRequest;
use App\Models\Equipment;
use App\Models\EquipmentPhoto;
use App\Services\Equipment\EquipmentPhotoService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class EquipmentPhotoController extends Controller
{
    public function __construct(
        private EquipmentPhotoService $photoService
    ) {
    }

    /**
     * Consultar fotografias de um equipamento.
     */
    public function index(int $equipment_id): JsonResponse
    {
        $equipment = Equipment::findOrFail($equipment_id);

        $photos = $this->photoService->getPhotos($equipment);

        return ApiResponse::success(
            $photos,
            'Fotografias do equipamento obtidas com sucesso.'
        );
    }

    /**
     * Adicionar uma fotografia a um equipamento.
     */
    public function store(
        StoreEquipmentPhotoRequest $request,
        int $equipment_id
    ): JsonResponse {
        $equipment = Equipment::findOrFail($equipment_id);

        $photo = $this->photoService->storePhoto(
            $equipment,
            $request->file('photo')
        );

        return ApiResponse::success(
            $photo,
            'Fotografia do equipamento adicionada com sucesso.'
        );
    }

    /**
     * Eliminar uma fotografia.
     */
    public function destroy(
        int $equipment_id,
        int $photo_id
    ): JsonResponse {
        $equipment = Equipment::findOrFail($equipment_id);

        $photo = EquipmentPhoto::query()
            ->where('equipment_id', $equipment->id)
            ->findOrFail($photo_id);

        $this->photoService->deletePhoto($photo);

        return ApiResponse::success(
            null,
            'Fotografia do equipamento eliminada com sucesso.'
        );
    }
}
