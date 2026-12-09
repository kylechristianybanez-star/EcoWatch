<?php

namespace App\Http\Controllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

abstract class Controller
{
    // Shared image validation rule (max 5 MB).
    protected const PHOTO_RULE = 'image|mimes:jpg,jpeg,png,webp|max:5120';

    /** Saves an uploaded photo to public/uploads/{folder}. */
    protected function storePhoto(?UploadedFile $file, string $folder)
    {
        if (! $file) {
            return null;
        }
        // Use MIME-detected extension instead of the uploaded filename.
        $fileName = Str::random(24).'.'.$file->extension();
        $file->move(public_path('uploads/'.$folder), $fileName);

        return 'uploads/'.$folder.'/'.$fileName;
    }

    /** Deletes an uploaded photo (used on failed saves). */
    protected function deletePhoto(?string $path)
    {
        if ($path && str_starts_with($path, 'uploads/') && file_exists(public_path($path))) {
            unlink(public_path($path));
        }
    }
}
