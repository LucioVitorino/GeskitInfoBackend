<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EquipmentManagementService
{
    /**
     * Consultar todas as categorias.
     */
    public function getCategories(): Collection
    {
        return EquipmentCategory::query()
            ->withCount('equipments')
            ->orderBy('name')
            ->get();
    }

    /**
     * Registar uma categoria.
     */
    public function createCategory(array $data): EquipmentCategory
    {
        return DB::transaction(function () use ($data) {
            return EquipmentCategory::create([
                'name' => trim($data['name']),
                'description' => $data['description'] ?? null,
            ]);
        });
    }

    /**
     * Actualizar uma categoria.
     */
    public function updateCategory(
        EquipmentCategory $category,
        array $data
    ): EquipmentCategory {
        return DB::transaction(function () use ($category, $data) {
            $lockedCategory = EquipmentCategory::query()
                ->lockForUpdate()
                ->findOrFail($category->id);

            if (array_key_exists('name', $data)) {
                $lockedCategory->name = trim($data['name']);
            }

            if (array_key_exists('description', $data)) {
                $lockedCategory->description = $data['description'];
            }

            $lockedCategory->save();

            return $lockedCategory->loadCount('equipments');
        });
    }

    /**
     * Consultar equipamentos com filtros e paginação.
     */
    public function getEquipments(
        array $filters = []
    ): LengthAwarePaginator {
        $query = Equipment::query()
            ->with('category:id,name');

        if (!empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(function ($builder) use ($search) {
                $builder->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['category_id'])) {
            $query->where(
                'category_id',
                $filters['category_id']
            );
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $perPage = min(
            max((int) ($filters['per_page'] ?? 15), 1),
            100
        );

        return $query
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Consultar um equipamento específico.
     */
    public function findEquipment(int $equipmentId): Equipment
    {
        return Equipment::query()
            ->with('category:id,name')
            ->findOrFail($equipmentId);
    }

    /**
     * Registar um equipamento com código gerado pelo Backend.
     */
    public function createEquipment(array $data): Equipment
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = $this->generateEquipmentCode();

            try {
                return DB::transaction(function () use ($data, $code) {
                    if (Equipment::query()->where('code', $code)->exists()) {
                        throw new EquipmentCodeCollisionException();
                    }

                    $equipment = Equipment::create([
                        'code' => $code,
                        'name' => trim($data['name']),
                        'category_id' => $data['category_id'],
                        'brand' => $data['brand'] ?? null,
                        'model' => $data['model'] ?? null,
                        'description' => $data['description'] ?? null,
                        'status' => 'DISPONIVEL',
                    ]);

                    return $equipment->load('category:id,name');
                });
            } catch (EquipmentCodeCollisionException) {
                continue;
            } catch (QueryException $exception) {
                $errorCode = $exception->errorInfo[1] ?? null;

                $isCodeCollision = (
                    $errorCode === 1062
                    && str_contains(
                        $exception->getMessage(),
                        'equipments_code_unique'
                    )
                );

                if (!$isCodeCollision) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException(
            'Não foi possível gerar um código único para o equipamento.'
        );
    }

    /**
     * Actualizar os dados de um equipamento.
     */
    public function updateEquipment(
        Equipment $equipment,
        array $data
    ): Equipment {
        return DB::transaction(function () use ($equipment, $data) {
            $lockedEquipment = Equipment::query()
                ->lockForUpdate()
                ->findOrFail($equipment->id);

            foreach (
                ['name', 'category_id', 'brand', 'model', 'description']
                as $field
            ) {
                if (array_key_exists($field, $data)) {
                    $lockedEquipment->{$field} = $field === 'name'
                        ? trim($data[$field])
                        : $data[$field];
                }
            }

            $lockedEquipment->save();

            return $lockedEquipment->load('category:id,name');
        });
    }

    /**
     * Actualizar o estado de um equipamento.
     */
    public function updateEquipmentStatus(
        Equipment $equipment,
        string $newStatus
    ): Equipment {
        return DB::transaction(function () use ($equipment, $newStatus) {
            $lockedEquipment = Equipment::query()
                ->lockForUpdate()
                ->findOrFail($equipment->id);

            if ($lockedEquipment->status === $newStatus) {
                return $lockedEquipment->load('category:id,name');
            }

            $lockedEquipment->status = $newStatus;
            $lockedEquipment->save();

            return $lockedEquipment->load('category:id,name');
        });
    }

    /**
     * Gerar um código alfanumérico aleatório.
     */
    private function generateEquipmentCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'EQP-' . $code;
    }
}

/**
 * Excepção interna para colisões detectadas antes da inserção.
 */
class EquipmentCodeCollisionException extends RuntimeException
{
}
