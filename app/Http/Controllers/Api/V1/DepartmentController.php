<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class DepartmentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): JsonResponse
    {
        // Consultar apenas os departamentos activos.
        $departments = Department::query()
            ->where('status', 'ACTIVO')
            ->orderBy('name')
            ->get(['id', 'name']);

        // Devolver a lista ao cliente.
        return ApiResponse::success(
            $departments,
            'Departamentos obtidos com sucesso.'
        );
    }
}
