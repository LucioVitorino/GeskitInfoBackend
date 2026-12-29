<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Requests\UpdateUserRoleRequest;
use App\Http\Requests\UpdateUserStatusRequest;
use App\Services\Users\UserManagementService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */

    public function __construct(
    private UserManagementService $userManagementService
) {}

    public function index(Request $request): JsonResponse
    {
        // Validar os parâmetros de consulta.
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'department_id' => ['sometimes', 'integer', 'exists:departments,id'],
            'role' => ['sometimes', 'in:SOLICITANTE,TECNICO'],
            'status' => ['sometimes', 'in:ACTIVO,INACTIVO'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // Construir a consulta de utilizadores.
        $query = User::query()
            ->select([
                'id',
                'full_name',
                'email',
                'department_id',
                'role_id',
                'status',
                'created_at',
            ])
            ->with([
                'department:id,name',
                'role:id,name',
            ]);

        // Aplicar pesquisa por nome ou e-mail.
        if (!empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function ($builder) use ($search) {
                $builder->where('full_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Filtrar por departamento.
        if (isset($filters['department_id'])) {
            $query->where(
                'department_id',
                $filters['department_id']
            );
        }

        // Filtrar por perfil funcional.
        if (isset($filters['role'])) {
            $query->whereHas('role', function ($builder) use ($filters) {
                $builder->where('name', $filters['role']);
            });
        }

        // Filtrar por estado da conta.
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Ordenar e paginar usando apenas valores validados.
        $page = $filters['page'] ?? 1;
        $perPage = $filters['per_page'] ?? 15;

        $users = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $pagination = [
            'items' => $users->items(),
            'current_page' => $users->currentPage(),
            'per_page' => $users->perPage(),
            'total_items' => $users->total(),
            'total_pages' => $users->lastPage(),
        ];

        return ApiResponse::success(
            $pagination,
            'Utilizadores obtidos com sucesso.'
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(int $user_id): JsonResponse
{
    // Procurar o utilizador e carregar os dados relacionados.
    $user = User::query()
        ->select([
            'id',
            'full_name',
            'email',
            'department_id',
            'role_id',
            'status',
            'created_at',
        ])
        ->with([
            'department:id,name',
            'role:id,name',
        ])
        ->findOrFail($user_id);

    return ApiResponse::success(
        $this->userResponseData($user),
        'Utilizador obtido com sucesso.'
    );
}



public function update(
    UpdateUserRequest $request,
    int $user_id
): JsonResponse {
    $actor = $request->user();

    if (!$actor instanceof User) {
        throw new AuthenticationException();
    }

    $data = $request->validated();

    $target = User::findOrFail($user_id);

    // Alteração do departamento de outro utilizador.
    if (array_key_exists('department_id', $data)) {
        if (count($data) !== 1) {
            throw new AuthorizationException(
                'A alteração do departamento deve ser efectuada separadamente das alterações do perfil.'
            );
        }

        $user = $this->userManagementService->updateDepartment(
            $actor,
            $target,
            (int) $data['department_id']
        );

        return ApiResponse::success(
            $this->userResponseData($user),
            'Departamento actualizado com sucesso.'
        );
    }

    // Actualização do próprio perfil.
    $user = $this->userManagementService->updateProfile(
        $actor,
        $target,
        $data
    );

    return ApiResponse::success(
        $this->userResponseData($user),
        'Utilizador actualizado com sucesso.'
    );
}


public function updateRole(
    UpdateUserRoleRequest $request,
    int $user_id
): JsonResponse {
    $actor = $request->user();

    if (!$actor instanceof User) {
        throw new AuthenticationException();
    }

    $target = User::findOrFail($user_id);

    $user = $this->userManagementService->updateRole(
        $actor,
        $target,
        $request->validated('role')
    );

    return ApiResponse::success(
        $this->userResponseData($user),
        'Perfil funcional actualizado com sucesso.'
    );
}

public function updateStatus(
    UpdateUserStatusRequest $request,
    int $user_id
): JsonResponse {
    $actor = $request->user();

    if (!$actor instanceof User) {
        throw new AuthenticationException();
    }

    $target = User::findOrFail($user_id);

    $user = $this->userManagementService->updateStatus(
        $actor,
        $target,
        $request->validated('status')
    );

    return ApiResponse::success(
        $this->userResponseData($user),
        'Estado da conta actualizado com sucesso.'
    );
}

private function userResponseData(User $user): array
{
    $user->loadMissing([
        'department:id,name',
        'role:id,name',
    ]);

    return [
        'id' => $user->id,
        'full_name' => $user->full_name,
        'email' => $user->email,
        'department_id' => $user->department_id,
        'role_id' => $user->role_id,
        'status' => $user->status,
        'created_at' => $user->created_at,
        'department' => $user->department ? [
            'id' => $user->department->id,
            'name' => $user->department->name,
        ] : null,
        'role' => $user->role ? [
            'id' => $user->role->id,
            'name' => $user->role->name,
        ] : null,
    ];
}

}
