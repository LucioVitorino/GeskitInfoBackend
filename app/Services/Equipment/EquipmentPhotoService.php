<?php

namespace App\Services\Equipment;

use App\Models\Equipment;
use App\Models\EquipmentPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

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
        $path = 'equipment/'.$equipment->id.'/'.Str::uuid().'.'
            .($photo->guessExtension() ?: 'bin');
        $writeAttempted = false;

        try {
            return DB::transaction(function () use (
                $equipment,
                $photo,
                $path,
                &$writeAttempted
            ) {
                $lockedEquipment = Equipment::query()
                    ->lockForUpdate()
                    ->findOrFail($equipment->id);

                if (
                    $lockedEquipment->photos()->count()
                    >= Equipment::MAX_PHOTOS
                ) {
                    throw new ConflictHttpException(
                        'O equipamento já atingiu o limite de fotografias.'
                    );
                }

                $writeAttempted = true;
                $storedPath = $photo->storeAs(
                    dirname($path),
                    basename($path),
                    self::STORAGE_DISK
                );

                if ($storedPath === false) {
                    throw new RuntimeException(
                        'Não foi possível armazenar a fotografia.'
                    );
                }

                return $lockedEquipment->photos()->create([
                    'path' => $storedPath,
                    'disk' => self::STORAGE_DISK,
                    'mime_type' => $photo->getMimeType(),
                    'size' => $photo->getSize(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($writeAttempted) {
                try {
                    $deleted = Storage::disk(self::STORAGE_DISK)->delete($path);

                    if (!$deleted) {
                        report(new RuntimeException(
                            'Não foi possível limpar o ficheiro da fotografia após falha no registo.'
                        ));
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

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