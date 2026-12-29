<?php

namespace App\Http\Controllers\Api\V1\Equipment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Equipment\StoreEquipmentCategoryRequest;
use App\Http\Requests\Equipment\UpdateEquipmentCategoryRequest;
use App\Models\EquipmentCategory;
use App\Services\Equipment\EquipmentManagementService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class EquipmentCategoryController extends Controller
{
    public function __construct(
        private EquipmentManagementService $equipmentService
    ) {
    }

    /**
     * Consultar todas as categorias.
     */
    public function index(): JsonResponse
    {
        $categories = $this->equipmentService->getCategories();

        return ApiResponse::success(
            $categories,
            'Categorias de equipamentos obtidas com sucesso.'
        );
    }

    /**
     * Registar uma categoria.
     */
    public function store(
        StoreEquipmentCategoryRequest $request
    ): JsonResponse {
        $category = $this->equipmentService->createCategory(
            $request->validated()
        );

        return ApiResponse::success(
            $category,
            'Categoria de equipamento registada com sucesso.'
        );
    }

    /**
     * Actualizar uma categoria.
     */
    public function update(
        UpdateEquipmentCategoryRequest $request,
        int $category_id
    ): JsonResponse {
        $category = EquipmentCategory::findOrFail($category_id);

        $updatedCategory = $this->equipmentService->updateCategory(
            $category,
            $request->validated()
        );

        return ApiResponse::success(
            $updatedCategory,
            'Categoria de equipamento actualizada com sucesso.'
        );
    }
}
