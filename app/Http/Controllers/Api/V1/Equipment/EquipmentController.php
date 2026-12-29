<?php

namespace App\Http\Controllers\Api\V1\Equipment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Equipment\StoreEquipmentRequest;
use App\Http\Requests\Equipment\UpdateEquipmentRequest;
use App\Models\Equipment;
use App\Services\Equipment\EquipmentManagementService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EquipmentController extends Controller
{
    public function __construct(
        private EquipmentManagementService $equipmentService
    ) {
    }

    /**
     * Consultar equipamentos com filtros e paginação.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'category_id' => [
                'sometimes',
                'integer',
                'exists:equipment_categories,id',
            ],
            'status' => ['sometimes', 'string', 'max:30'],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $equipments = $this->equipmentService->getEquipments(
            $filters
        );

        return ApiResponse::success(
            $equipments,
            'Equipamentos obtidos com sucesso.'
        );
    }

    /**
     * Consultar um equipamento específico.
     */
    public function show(int $equipment_id): JsonResponse
    {
        $equipment = $this->equipmentService->findEquipment(
            $equipment_id
        );

        return ApiResponse::success(
            $equipment,
            'Equipamento obtido com sucesso.'
        );
    }

    /**
     * Registar um equipamento.
     */
    public function store(
        StoreEquipmentRequest $request
    ): JsonResponse {
        $equipment = $this->equipmentService->createEquipment(
            $request->validated()
        );

        return ApiResponse::success(
            $equipment,
            'Equipamento registado com sucesso.'
        );
    }

    /**
     * Actualizar os dados de um equipamento.
     */
    public function update(
        UpdateEquipmentRequest $request,
        int $equipment_id
    ): JsonResponse {
        $equipment = Equipment::findOrFail($equipment_id);

        $updatedEquipment = $this->equipmentService->updateEquipment(
            $equipment,
            $request->validated()
        );

        return ApiResponse::success(
            $updatedEquipment,
            'Equipamento actualizado com sucesso.'
        );
    }
}
