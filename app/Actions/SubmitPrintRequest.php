<?php

namespace App\Actions;

use App\Models\FilamentProduct;
use App\Models\PrintRequest;
use App\Models\User;
use App\Notifications\PrintRequestReceived;
use App\Support\PrintRequestUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Store a print request a visitor sent through the owner's share link.
 */
class SubmitPrintRequest
{
    /**
     * Colors can only be filaments the share link shows, so visitors pick from what is in stock.
     * The file is an STL or a ZIP; both go in `stl`, the name the Android app sends.
     *
     * @return array<string, mixed>
     */
    public static function rules(User $owner): array
    {
        return [
            'requester_name' => ['required', 'string', 'max:100'],
            'requester_contact' => ['nullable', 'string', 'max:255'],
            'stl' => ['nullable', 'required_without:model_url', ...PrintRequestUpload::rules()],
            'model_url' => ['nullable', 'required_without:stl', 'url:http,https', 'max:2048'],
            'colors' => ['nullable', 'array', 'max:'.PrintRequest::MAX_COLORS],
            'colors.*' => ['integer', 'distinct', Rule::in(FilamentProduct::query()->inStockFor($owner)->pluck('id'))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  string  $requesterEmail  The requester's verified sign-in email; it is also the contact.
     */
    public function handle(User $owner, array $input, string $requesterEmail): PrintRequest
    {
        $input['requester_contact'] = $requesterEmail;

        $data = Validator::make($input, self::rules($owner), [
            'stl.required_without' => 'Upload an STL or ZIP file or paste a link to the model.',
            'model_url.required_without' => 'Paste a link to the model or upload an STL or ZIP file.',
            'stl.extensions' => 'Upload an STL or ZIP file.',
            'colors.max' => 'Pick at most '.PrintRequest::MAX_COLORS.' colors.',
            'colors.*.in' => 'Pick colors from the list.',
        ])->validate();

        $printRequest = new PrintRequest([
            'requester_name' => $data['requester_name'],
            'requester_contact' => $data['requester_contact'] ?? null,
            'model_url' => $data['model_url'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);
        $printRequest->uuid = (string) Str::uuid();
        $printRequest->requester_email = Str::lower($requesterEmail);
        $printRequest->user()->associate($owner);

        $stl = $data['stl'] ?? null;
        if ($stl instanceof UploadedFile) {
            $printRequest->forceFill(PrintRequestUpload::store($stl, $printRequest->uuid));
        }

        try {
            DB::transaction(function () use ($printRequest, $data) {
                $printRequest->save();
                if ($printRequest->stl_path) {
                    $printRequest->recordCurrentFile();
                }
                $printRequest->colors()->attach(collect(array_values($data['colors'] ?? []))
                    ->mapWithKeys(fn (int|string $id, int $position) => [(int) $id => ['position' => $position]])
                    ->all());
            });
        } catch (\Throwable $e) {
            if ($printRequest->stl_path) {
                Storage::disk('local')->delete($printRequest->stl_path);
            }

            throw $e;
        }

        if ($owner->emails_print_requests && $owner->email && $printRequest->claimOwnerEmail()) {
            $owner->notify(new PrintRequestReceived($printRequest));
        }

        return $printRequest;
    }
}
