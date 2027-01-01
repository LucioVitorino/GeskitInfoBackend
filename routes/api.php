
<?php

use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Auth\RefreshController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\Equipment\EquipmentCategoryController;
use App\Http\Controllers\Api\V1\Equipment\EquipmentController;
use App\Http\Controllers\Api\V1\Equipment\EquipmentPhotoController;
use App\Http\Controllers\Api\V1\Requests\RequestDraftController;
use App\Http\Controllers\Api\V1\UserController;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::get('/test', function () {
    return ApiResponse::success(
        [
            'version' => '1.0.0',
            'status' => 'operational',
        ],
        'GesKitInfo API está operacional.'
    );
});

Route::post('/auth/register', RegisterController::class);

Route::post('/auth/login', LoginController::class);

Route::post('/auth/refresh', RefreshController::class);

Route::get('/departments', [DepartmentController::class, 'index']);

Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::get('/auth/me', MeController::class);
    Route::post('/auth/logout', LogoutController::class);

    Route::post('/request-drafts/active', [
        RequestDraftController::class,
        'active',
    ]);
    Route::get('/request-drafts/{draftId}', [
        RequestDraftController::class,
        'show',
    ])->whereNumber('draftId');
    Route::post('/request-drafts/{draftId}/operations', [
        RequestDraftController::class,
        'storeOperation',
    ])->whereNumber('draftId');
    Route::get('/request-drafts/{draftId}/operations', [
        RequestDraftController::class,
        'indexOperations',
    ])->whereNumber('draftId');
    Route::post('/request-drafts/{draftId}/cancel', [
        RequestDraftController::class,
        'cancel',
    ])->whereNumber('draftId');
    Route::post('/request-drafts/{draftId}/submit', [
        RequestDraftController::class,
        'submit',
    ])->whereNumber('draftId');

    Route::get('/users', [UserController::class, 'index']);

    Route::get('/users/{user_id}', [UserController::class, 'show']);

    Route::patch('/users/{user_id}', [UserController::class, 'update']);

    Route::patch('/users/{user_id}/role', [UserController::class, 'updateRole']);

    Route::patch('/users/{user_id}/status', [UserController::class, 'updateStatus']);

    // Categorias de equipamentos.
    Route::get('/equipment-categories', [
        EquipmentCategoryController::class,
        'index',
    ]);

    Route::post('/equipment-categories', [
        EquipmentCategoryController::class,
        'store',
    ]);

    Route::patch('/equipment-categories/{category_id}', [
        EquipmentCategoryController::class,
        'update',
    ]);

    // Equipamentos.
    Route::get('/equipments', [
        EquipmentController::class,
        'index',
    ]);

    Route::get('/equipments/{equipment_id}', [
        EquipmentController::class,
        'show',
    ]);

    Route::post('/equipments', [
        EquipmentController::class,
        'store',
    ]);

    Route::patch('/equipments/{equipment_id}', [
        EquipmentController::class,
        'update',
    ]);

    Route::patch('/equipments/{equipment_id}/status', [
        EquipmentController::class,
        'updateStatus',
    ]);

    // Fotografias dos equipamentos.
    Route::get('/equipments/{equipment_id}/photos', [
        EquipmentPhotoController::class,
        'index',
    ]);

    Route::post('/equipments/{equipment_id}/photos', [
        EquipmentPhotoController::class,
        'store',
    ]);

    Route::delete('/equipments/{equipment_id}/photos/{photo_id}', [
        EquipmentPhotoController::class,
        'destroy',
    ]);
});
