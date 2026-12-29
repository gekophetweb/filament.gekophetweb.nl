<?php

namespace App\Actions;

use App\Models\PrintRequest;
use App\Models\PrintRequestMessage;
use App\Models\User;
use App\Notifications\PrintRequestAnswered;
use App\Support\PrintRequestUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The requester writes in the chat on one of their own print requests, from the share page or the app, and can
 * send an updated file with it. That file becomes the one to print; earlier ones are kept.
 */
class AnswerPrintRequest
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'body' => ['nullable', 'required_without:stl', 'string', 'max:'.PrintRequest::MAX_MESSAGE_LENGTH],
            'stl' => ['nullable', ...PrintRequestUpload::rules()],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'body.required_without' => 'Write a message or add a file first.',
            'stl.extensions' => 'Upload an STL or ZIP file.',
        ];
    }

    public function handle(User $owner, PrintRequest $printRequest, ?string $body, ?UploadedFile $file = null): PrintRequestMessage
    {
        // A name of its own, so an earlier version is never overwritten.
        $upload = $file ? PrintRequestUpload::store($file, $printRequest->uuid.'-'.Str::lower(Str::random(12))) : null;

        try {
            $message = DB::transaction(function () use ($printRequest, $body, $upload): PrintRequestMessage {
                $message = $printRequest->addMessage($body, fromOwner: false);

                if ($upload) {
                    $printRequest->forceFill($upload)->save();
                    $printRequest->recordCurrentFile($message);
                }

                return $message;
            });
        } catch (\Throwable $e) {
            if ($upload) {
                Storage::disk('local')->delete($upload['stl_path']);
            }

            throw $e;
        }

        if ($owner->emails_print_requests && $owner->email && $printRequest->claimOwnerEmail()) {
            $owner->notify(new PrintRequestAnswered($printRequest, $message));
        }

        return $message;
    }
}
