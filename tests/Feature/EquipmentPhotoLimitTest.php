<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\EquipmentPhoto;
use App\Models\User;
use App\Services\Auth\RegisterUserService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\UserRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class EquipmentPhotoLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $accessToken;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed([DepartmentSeeder::class, UserRoleSeeder::class]);

        $departmentId = (int) Department::query()
            ->where('name', 'DTI - Serviços Técnicos')
            ->value('id');

        $this->user = app(RegisterUserService::class)->register([
            'full_name' => 'Utilizador de Fotografias',
            'email' => 'photos-'.uniqid().'@isptec.co.ao',
            'department_id' => $departmentId,
            'password' => 'Password123!',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'Password123!',
            'device_id' => 'photos-device-'.uniqid(),
        ])->assertOk();

        $this->accessToken = $login->json('data.access_token');
    }

    public function test_uploads_from_first_through_fifth_succeed_and_sixth_is_rejected_without_extra_file_or_record(): void
    {
        $equipment = $this->createEquipment();
        $first = $this->upload($equipment, 'photo-1.jpg')
            ->assertOk()
            ->json('data');
        $this->assertDatabaseHas('equipment_photos', ['id' => $first['id']]);

        for ($number = 2; $number <= Equipment::MAX_PHOTOS; $number++) {
            $this->upload($equipment, 'photo-'.$number.'.jpg')->assertOk();
        }

        $this->assertSame(
            Equipment::MAX_PHOTOS,
            $equipment->photos()->count()
        );
        $filesBeforeRejection = Storage::disk('public')->allFiles();
        $this->assertCount(Equipment::MAX_PHOTOS, $filesBeforeRejection);

        $this->upload($equipment, 'photo-6.jpg')
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT');

        $this->assertSame(
            Equipment::MAX_PHOTOS,
            $equipment->photos()->count()
        );
        $this->assertSame(
            Equipment::MAX_PHOTOS,
            count(Storage::disk('public')->allFiles())
        );
        $this->assertEqualsCanonicalizing(
            $filesBeforeRejection,
            Storage::disk('public')->allFiles()
        );
    }

    public function test_deleting_a_photo_allows_uploading_a_replacement(): void
    {
        $equipment = $this->createEquipment();
        $firstPhoto = null;

        for ($number = 1; $number <= Equipment::MAX_PHOTOS; $number++) {
            $response = $this->upload($equipment, 'delete-'.$number.'.jpg')->assertOk();
            $firstPhoto ??= $response->json('data');
        }

        $this->withToken($this->accessToken)
            ->deleteJson(
                '/api/v1/equipments/'.$equipment->id.'/photos/'.$firstPhoto['id']
            )
            ->assertOk();

        Storage::disk('public')->assertMissing($firstPhoto['path']);
        $this->upload($equipment, 'replacement.jpg')->assertOk();

        $this->assertSame(
            Equipment::MAX_PHOTOS,
            $equipment->photos()->count()
        );
        $this->assertCount(
            Equipment::MAX_PHOTOS,
            Storage::disk('public')->allFiles()
        );
    }

    public function test_photo_limits_are_independent_between_equipment(): void
    {
        $fullEquipment = $this->createEquipment();
        $otherEquipment = $this->createEquipment();

        for ($number = 1; $number <= Equipment::MAX_PHOTOS; $number++) {
            $this->upload($fullEquipment, 'full-'.$number.'.jpg')->assertOk();
        }

        $this->upload($otherEquipment, 'other-1.jpg')->assertOk();

        $this->assertSame(
            Equipment::MAX_PHOTOS,
            $fullEquipment->photos()->count()
        );
        $this->assertSame(1, $otherEquipment->photos()->count());
    }

    public function test_database_record_failure_removes_the_stored_file(): void
    {
        $equipment = $this->createEquipment();
        EquipmentPhoto::creating(function (): void {
            throw new RuntimeException('Simulated photo record failure.');
        });

        $this->upload($equipment, 'database-failure.jpg')
            ->assertStatus(500)
            ->assertJsonPath('errors.code', 'INTERNAL_SERVER_ERROR');

        $this->assertSame(0, $equipment->photos()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_storage_failure_does_not_create_a_photo_record(): void
    {
        $equipment = $this->createEquipment();
        $fakeDisk = Storage::disk('public');

        Storage::shouldReceive('disk')
            ->with('public')
            ->twice()
            ->andThrow(new RuntimeException('Simulated storage failure.'));

        $this->upload($equipment, 'storage-failure.jpg')
            ->assertStatus(500)
            ->assertJsonPath('errors.code', 'INTERNAL_SERVER_ERROR');

        $this->assertSame(0, $equipment->photos()->count());
        $this->assertSame([], $fakeDisk->allFiles());
    }

    private function upload(Equipment $equipment, string $filename)
    {
        return $this->withToken($this->accessToken)->post(
            '/api/v1/equipments/'.$equipment->id.'/photos',
            ['photo' => UploadedFile::fake()->image($filename)],
            ['Accept' => 'application/json']
        );
    }

    private function createEquipment(): Equipment
    {
        $category = EquipmentCategory::query()->create([
            'name' => 'Categoria fotos '.uniqid(),
            'description' => 'Fixture para limite de fotografias.',
        ]);

        return Equipment::query()->create([
            'code' => 'EQP-'.strtoupper(substr(uniqid(), -8)),
            'name' => 'Equipamento com limite de fotografias',
            'category_id' => $category->id,
            'status' => 'DISPONIVEL',
        ]);
    }
}
