<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use App\Exceptions\EmailAlreadyRegisteredException;

class RegisterUserService
{
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data) {

            $email = mb_strtolower(trim($data['email']));

            // Verificar se o e-mail já está registado.
            if (User::where('email', $email)->exists()) {
               throw new EmailAlreadyRegisteredException();
            }

            // Obter o perfil definido pelo sistema.
            $role = UserRole::where('name', 'SOLICITANTE')
                ->firstOrFail();

            // Preparar o utilizador.
            $user = new User();

            $user->full_name = trim($data['full_name']);
            $user->email = $email;
            $user->password_hash = $data['password'];

            // Atribuições controladas pelo Backend.
            $user->department_id = $data['department_id'];
            $user->role_id = $role->id;

            // Valores iniciais da conta.
            $user->is_master_technician = false;
            $user->failed_login_attempts = 0;
            $user->login_blocked = false;
            $user->status = 'ACTIVO';

            $user->save();

            return $user;
        });
    }
}