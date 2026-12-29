<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use RuntimeException;

class EquipmentPhotoService
{
    /**
     * Disco utilizado para armazenar as fotografias.
     */
    private const STORAGE_DISK = 'public';

    /**
     * Consultar as fotografias de um equipamento.
     */
    public function getPhotos(Equipment $equipment): Collection
    {
        return $equipment->photos()
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Armazenar uma fotografia e registar os seus metadados.
     */
    public function storePhoto(
        Equipment $equipment,
        UploadedFile $photo
    ): EquipmentPhoto {
        $path = $photo->store(
            'equipment/' . $equipment->id,
            self::STORAGE_DISK
        );

        if ($path === false) {
            throw new RuntimeException(
                'Não foi possível armazenar a fotografia.'
            );
        }

        try {
            return DB::transaction(function () use (
                $equipment,
                $photo,
                $path
            ) {
                return $equipment->photos()->create([
                    'path' => $path,
                    'disk' => self::STORAGE_DISK,
                    'mime_type' => $photo->getMimeType(),
                    'size' => $photo->getSize(),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(self::STORAGE_DISK)->delete($path);

            throw $exception;
        }
    }

    /**
     * Eliminar uma fotografia e o respectivo ficheiro.
     */
    public function deletePhoto(
        EquipmentPhoto $photo
    ): void {
        $disk = Storage::disk($photo->disk);

        $deletedPath = $photo->path;

        DB::transaction(function () use ($photo) {
            $photo->delete();
        });

        if ($disk->exists($deletedPath)) {
            $deleted = $disk->delete($deletedPath);

            if (!$deleted) {
                throw new RuntimeException(
                    'O registo foi eliminado, mas não foi possível remover o ficheiro.'
                );
            }
        }
    }
}
