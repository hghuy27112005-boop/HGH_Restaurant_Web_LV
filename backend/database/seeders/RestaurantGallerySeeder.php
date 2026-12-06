<?php

namespace Database\Seeders;

use App\Models\RestaurantPhoto;
use App\Models\TableType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class RestaurantGallerySeeder extends Seeder
{
    public function run(): void
    {
        $entries = [
            1 => [null, 'Mặt tiền Nhà hàng HGH', 'HGH Restaurant exterior'],
            2 => [null, 'Không gian chính', 'Main interior'],
            3 => [2, 'Bàn 2 người', '2-person table'],
            4 => [5, 'Bàn ghế băng · 5 khách', 'Booth table · 5 guests'],
            5 => [10, 'Bàn tròn · 10 khách', 'Round table · 10 guests'],
            6 => [15, 'Bàn dài · 15 khách', 'Long table · 15 guests'],
        ];

        // Validate every source image before removing anything from public/tables.
        $sources = [];
        foreach ($entries as $number => [$capacity]) {
            $source = public_path("pics/HGH_Restaurant_pic{$number}.png");
            if (!is_file($source) || filesize($source) > 5 * 1024 * 1024 || (@getimagesize($source)['mime'] ?? null) !== 'image/png') {
                throw new \RuntimeException("Missing or invalid restaurant seed image: HGH_Restaurant_pic{$number}.png");
            }
            $sources[$number] = ['path' => $source, 'hash' => hash_file('sha256', $source), 'capacity' => $capacity];
        }

        $this->refreshPublicTableImages($sources);

        $disk = Storage::disk('public');
        $existing = RestaurantPhoto::whereNull('table_number')->orderBy('id')->get();
        $usedPhotoIds = [];

        foreach ($entries as $number => [$capacity, $captionVi, $captionEn]) {
            $source = $sources[$number];
            $publicTablePath = $capacity === null ? null : "tables/HGH_Restaurant_pic{$number}.png";
            $typeId = $capacity === null ? null : TableType::where('is_default', true)->where('capacity', $capacity)->value('table_type_id');
            $photo = $existing->first(function ($item) use ($source, $capacity, $typeId, $disk, &$usedPhotoIds) {
                if (isset($usedPhotoIds[$item->id])) return false;
                if ($capacity === null && ($item->table_capacity !== null || $item->table_type_id !== null)) return false;
                if ($capacity !== null && $item->table_type_id !== $typeId
                    && !($item->table_type_id === null && ($item->table_capacity === $capacity || $item->table_capacity === null))) return false;
                return $this->photoHash($item, $disk) === $source['hash'];
            });

            // Reuse the previous canonical seed record if a source image changed.
            if (!$photo) {
                $seedPrefix = "restaurant-gallery/seed/HGH_Restaurant_pic{$number}-";
                $photo = $existing->first(fn ($item) => !isset($usedPhotoIds[$item->id])
                    && $item->table_number === null && str_starts_with($item->path, $seedPrefix));
            }

            $newPath = null;
            if (!$photo && $publicTablePath !== null) {
                $photo = RestaurantPhoto::firstOrNew(['path' => $publicTablePath]);
            } elseif (!$photo) {
                $newPath = "restaurant-gallery/seed/HGH_Restaurant_pic{$number}-" . substr($source['hash'], 0, 12) . '.png';
                $photo = RestaurantPhoto::firstOrNew(['path' => $newPath]);
                if (!$disk->exists($newPath) && !$disk->put($newPath, file_get_contents($source['path']))) {
                    throw new \RuntimeException('Unable to store restaurant seed image.');
                }
            }

            $oldPath = $photo->exists ? $photo->path : null;
            try {
                $photo->fill([
                    'path' => $publicTablePath ?? $photo->path,
                    'table_number' => null,
                    'table_type_id' => $typeId,
                    'table_capacity' => $capacity,
                    'caption_vi' => $photo->caption_vi ?: $captionVi,
                    'caption_en' => $photo->caption_en ?: $captionEn,
                    'sort_order' => $photo->exists ? $photo->sort_order : $number,
                    'is_illustration' => true,
                ])->save();
            } catch (\Throwable $exception) {
                if ($newPath && !$photo->exists) $disk->delete($newPath);
                throw $exception;
            }

            $usedPhotoIds[$photo->id] = true;
            if ($oldPath && $oldPath !== $photo->path && $disk->exists($oldPath)
                && !RestaurantPhoto::where('path', $oldPath)->where('id', '!=', $photo->id)->exists()) {
                $disk->delete($oldPath);
            }
        }
    }

    private function refreshPublicTableImages(array $sources): void
    {
        $directory = public_path('tables');
        if (is_link($directory)) {
            throw new \RuntimeException('The public/tables image directory cannot be a symbolic link.');
        }
        if (file_exists($directory) && !is_dir($directory)) {
            throw new \RuntimeException('The public/tables image path is not a directory.');
        }
        if (!is_dir($directory) && !File::makeDirectory($directory, 0755, true)) {
            throw new \RuntimeException('Unable to create the public/tables image directory.');
        }

        $imageExtensions = ['avif', 'bmp', 'gif', 'ico', 'jpeg', 'jpg', 'png', 'svg', 'tif', 'tiff', 'webp'];
        foreach (File::files($directory) as $file) {
            if (in_array(strtolower($file->getExtension()), $imageExtensions, true) && !File::delete($file->getPathname())) {
                throw new \RuntimeException('Unable to clear an existing image from public/tables.');
            }
        }

        foreach ($sources as $number => $source) {
            $target = $directory . DIRECTORY_SEPARATOR . "HGH_Restaurant_pic{$number}.png";
            if (!copy($source['path'], $target)) {
                throw new \RuntimeException("Unable to copy HGH_Restaurant_pic{$number}.png to public/tables.");
            }
        }
    }

    private function photoHash(RestaurantPhoto $photo, $disk): ?string
    {
        if (str_starts_with($photo->path, 'tables/')) {
            if (!preg_match('#^tables/HGH_Restaurant_pic[1-6]\.png$#', $photo->path)) return null;
            $path = public_path($photo->path);
            return is_file($path) ? hash_file('sha256', $path) : null;
        }

        return $disk->exists($photo->path) ? hash_file('sha256', $disk->path($photo->path)) : null;
    }
}
