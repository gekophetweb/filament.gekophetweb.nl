<?php

namespace App\Support;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * An STL or ZIP a requester uploads, with a new print request or later as an updated file.
 */
class PrintRequestUpload
{
    /** Folder on the local (private) disk that holds uploaded STL and ZIP files. */
    public const DIRECTORY = 'print-requests';

    /** @return list<mixed> */
    public static function rules(): array
    {
        $maxKilobytes = (int) config('access.print_request_max_upload_mb') * 1024;

        return ['bail', 'file', 'extensions:stl,zip', "max:{$maxKilobytes}", self::readableZip(...)];
    }

    /**
     * Store the file as $name (without extension) and return the print request's stl_* columns for it. An STL is
     * measured here, from the upload itself, so the estimate is there for the owner's email. A ZIP is not measured.
     *
     * @return array{stl_path: string, stl_original_name: string, stl_size: int, stl_volume: ?float, stl_dimensions: ?array<int, float>}
     */
    public static function store(UploadedFile $file, string $name): array
    {
        $isZip = self::isZip($file);
        $measurement = $isZip ? null : StlMeasurement::fromFile((string) $file->getRealPath());

        return [
            'stl_original_name' => Str::limit(basename($file->getClientOriginalName()), 250, ''),
            'stl_size' => (int) $file->getSize(),
            'stl_volume' => $measurement?->volume,
            'stl_dimensions' => $measurement ? array_map(fn (float $size) => round($size, 1), $measurement->dimensions) : null,
            'stl_path' => (string) $file->storeAs(self::DIRECTORY, $name.($isZip ? '.zip' : '.stl'), 'local'),
        ];
    }

    /**
     * A file named .zip must be a ZIP with something in it. Only its index is read; it is never unpacked here.
     */
    private static function readableZip(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! self::isZip($value)) {
            return;
        }

        $zip = new ZipArchive;
        $isReadable = $zip->open((string) $value->getRealPath(), ZipArchive::RDONLY) === true;

        if (! $isReadable || $zip->numFiles === 0) {
            $fail('This ZIP file is empty or cannot be read.');
        }

        if ($isReadable) {
            $zip->close();
        }
    }

    private static function isZip(UploadedFile $file): bool
    {
        return Str::lower($file->getClientOriginalExtension()) === 'zip';
    }
}
