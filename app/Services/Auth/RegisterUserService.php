<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\QueryException;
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

            try {
                $user->save();
            } catch (QueryException $exception) {
                if (!$this->isUsersEmailUniqueViolation($exception)) {
                    throw $exception;
                }

                throw new EmailAlreadyRegisteredException();
            }

            return $user;
        });
    }

    private function isUsersEmailUniqueViolation(
        QueryException $exception
    ): bool {
        $driver = $exception->getConnectionDetails()['driver'] ?? null;
        $errorInfo = $exception->errorInfo
            ?? $exception->getPrevious()?->errorInfo
            ?? [];
        $nativeCode = $errorInfo[1] ?? null;
        $message = $exception->getMessage();

        if ($driver === 'mysql') {
            return $nativeCode === 1062
                && str_contains($message, 'users_email_unique');
        }

        if ($driver !== 'sqlite' || !in_array($nativeCode, [19, 2067], true)) {
            return false;
        }

        if (!preg_match(
            '/unique constraint failed:\s*([^\r\n(]+)/i',
            $message,
            $matches
        )) {
            return false;
        }

        $columns = array_map(
            static fn (string $column): string => strtolower(trim(
                $column,
                " `\"[]\t\n\r\0\x0B"
            )),
            explode(',', $matches[1])
        );

        return $columns === ['users.email'];
    }
}
