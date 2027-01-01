<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class MasterTechnicianSeeder extends Seeder
{
    public function run(): void
    {
        $name = config('geskitinfo.master_seed.name');
        $email = config('geskitinfo.master_seed.email');
        $password = config('geskitinfo.master_seed.password');

        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 255) {
            throw new RuntimeException(
                'A configuracao do nome do Tecnico Master e invalida ou esta em falta.'
            );
        }

        if (
            !is_string($email)
            || trim($email) === ''
            || mb_strlen(trim($email)) > 255
            || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new RuntimeException(
                'A configuracao do email do Tecnico Master e invalida ou esta em falta.'
            );
        }

        if (!is_string($password) || $password === '') {
            throw new RuntimeException(
                'A configuracao da palavra-passe do Tecnico Master esta em falta.'
            );
        }

        $name = trim($name);
        $email = mb_strtolower(trim($email));

        DB::transaction(function () use ($name, $email, $password): void {
            $department = Department::query()
                ->where('name', 'like', 'DTI -%')
                ->lockForUpdate()
                ->first();

            if (!$department) {
                throw new RuntimeException(
                    'O departamento DTI nao existe.'
                );
            }

            if ($department->status !== 'ACTIVO') {
                throw new RuntimeException(
                    'O departamento DTI existe, mas esta inactivo.'
                );
            }

            $role = UserRole::query()
                ->where('name', 'TECNICO')
                ->first();

            if (!$role) {
                throw new RuntimeException(
                    'O papel TECNICO nao esta configurado na base de dados.'
                );
            }

            $existingUser = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($existingUser) {
                $isSameMaster = $existingUser->full_name === $name
                    && (int) $existingUser->department_id === (int) $department->id
                    && $existingUser->role?->name === 'TECNICO'
                    && $existingUser->is_master_technician === true
                    && $existingUser->status === 'ACTIVO'
                    && Hash::check($password, $existingUser->password_hash);

                if ($isSameMaster) {
                    return;
                }

                throw new RuntimeException(
                    'Ja existe um utilizador com o email configurado; nenhuma alteracao foi aplicada.'
                );
            }

            $user = new User();
            $user->full_name = $name;
            $user->email = $email;
            $user->password_hash = $password;
            $user->department_id = $department->id;
            $user->role_id = $role->id;
            $user->is_master_technician = true;
            $user->status = 'ACTIVO';
            $user->save();
        }, attempts: 3);
    }
}