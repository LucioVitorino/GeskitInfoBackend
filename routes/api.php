
<?php

use Illuminate\Support\Facades\Route;
use App\Support\ApiResponse;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\UserController;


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

Route::get('/departments', [DepartmentController::class, 'index']);

Route::get('/users', [UserController::class, 'index']);

Route::get('/users/{user_id}', [UserController::class, 'show']);

Route::patch('/users/{user_id}', [UserController::class, 'update']);

Route::patch('/users/{user_id}/role', [UserController::class, 'updateRole']);

Route::patch('/users/{user_id}/status', [UserController::class, 'updateStatus']);

