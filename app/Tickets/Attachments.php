<?php

namespace App\Tickets;

use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketReply;
use App\Support\Demo;
use Closure;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Files on ticket messages, sent by clients and staff on the ticket page or by email.
 *
 * The files come from outside, so: only listed types are taken, the content must match the type,
 * they are stored in private storage under a random name without an ending, and they are always
 * sent back with a type from this list, never one the sender chose.
 */
class Attachments
{
    public const MAX_FILES = 5;

    /**
     * What one client may upload in 24 hours, so an account cannot fill the disk.
     */
    public const CLIENT_BYTES_PER_DAY = 100 * 1024 * 1024;

    /**
     * Types a browser may show by itself. SVG is not one of them: it can hold scripts.
     *
     * @var list<string>
     */
    public const PICTURES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const FOLDER = 'ticket-attachments';

    private const OFFICE = 'application/vnd.openxmlformats-officedocument';

    private const OPEN_DOCUMENT = 'application/vnd.oasis.opendocument';

    /**
     * Office files are ZIP files with a set layout, so either can look like the other.
     */
    private const ZIP = [
        'application/zip', 'application/x-zip-compressed',
        self::OFFICE.'.wordprocessingml.document', self::OFFICE.'.spreadsheetml.sheet',
        self::OPEN_DOCUMENT.'.text', self::OPEN_DOCUMENT.'.spreadsheet',
    ];

    /**
     * Allowed endings: the type the file is sent back with, and what its content may look like.
     * An empty list means plain text.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const TYPES = [
        'jpg' => ['image/jpeg', ['image/jpeg']],
        'jpeg' => ['image/jpeg', ['image/jpeg']],
        'png' => ['image/png', ['image/png']],
        'gif' => ['image/gif', ['image/gif']],
        'webp' => ['image/webp', ['image/webp']],
        'heic' => ['image/heic', ['image/heic', 'image/heif']],
        'pdf' => ['application/pdf', ['application/pdf']],
        'txt' => ['text/plain', []],
        'log' => ['text/plain', []],
        'csv' => ['text/csv', []],
        'json' => ['application/json', []],
        'xml' => ['application/octet-stream', []],
        'conf' => ['text/plain', []],
        'ini' => ['text/plain', []],
        'zip' => ['application/zip', self::ZIP],
        'gz' => ['application/gzip', ['application/gzip', 'application/x-gzip']],
        'docx' => [self::OFFICE.'.wordprocessingml.document', self::ZIP],
        'xlsx' => [self::OFFICE.'.spreadsheetml.sheet', self::ZIP],
        'odt' => [self::OPEN_DOCUMENT.'.text', self::ZIP],
        'ods' => [self::OPEN_DOCUMENT.'.spreadsheet', self::ZIP],
    ];

    /**
     * The shared demo sign-ins would make the demo a public place to put files, so it takes none.
     */
    public static function enabled(): bool
    {
        return (bool) setting('tickets.attachments') && ! Demo::isEnabled();
    }

    /**
     * The size limit of one file from the settings.
     */
    public static function maxBytes(): int
    {
        return max(1, (int) setting('tickets.attachment_mb')) * 1024 * 1024;
    }

    /**
     * The size limit of one uploaded file. PHP's own limit on this server can be lower.
     */
    public static function maxUploadBytes(): int
    {
        return (int) min(self::maxBytes(), UploadedFile::getMaxFilesize());
    }

    /**
     * For the "accept" attribute of a file field.
     */
    public static function accept(): string
    {
        return implode(',', array_map(fn (string $type): string => '.'.$type, array_keys(self::TYPES)));
    }

    /**
     * Validation rules for the "files" field of a ticket form. Pass the client for their daily limit.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(?Client $client = null): array
    {
        if (! self::enabled()) {
            return [];
        }

        return [
            'files' => ['nullable', 'array', 'max:'.self::MAX_FILES, function (string $attribute, mixed $files, Closure $fail) use ($client): void {
                $size = array_sum(array_map(fn (mixed $file): int => $file instanceof UploadedFile ? (int) $file->getSize() : 0, (array) $files));

                if ($client !== null && $size > self::bytesLeftToday($client)) {
                    $fail(__('You sent many files today. Please try again tomorrow.'));
                }
            }],
            'files.*' => ['file', function (string $attribute, mixed $file, Closure $fail): void {
                $problem = $file instanceof UploadedFile && $file->isValid()
                    ? self::problem((string) $file->getRealPath(), $file->getClientOriginalName())
                    : null;

                if ($problem !== null) {
                    $fail($problem);
                }
            }],
        ];
    }

    /**
     * The checked uploads of a request, ready for TicketDesk.
     *
     * Every file is checked here once more, just before it is used.
     *
     * @return list<array{name: string, path: string}>
     *
     * @throws ValidationException
     */
    public static function fromRequest(Request $request): array
    {
        if (! self::enabled()) {
            return [];
        }

        $files = array_values(array_filter(Arr::wrap($request->file('files')), fn (mixed $file): bool => $file instanceof UploadedFile));

        if (count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => __('validation.max.array', ['attribute' => 'files', 'max' => self::MAX_FILES])]);
        }

        return array_map(function (UploadedFile $file): array {
            $problem = $file->isValid()
                ? self::problem((string) $file->getRealPath(), $file->getClientOriginalName())
                : __('validation.uploaded', ['attribute' => self::cleanName($file->getClientOriginalName())]);

            if ($problem !== null) {
                throw ValidationException::withMessages(['files' => $problem]);
            }

            return ['name' => $file->getClientOriginalName(), 'path' => (string) $file->getRealPath()];
        }, $files);
    }

    public static function bytesLeftToday(Client $client): int
    {
        $used = (int) TicketAttachment::query()
            ->where('created_at', '>=', now()->subDay())
            ->whereHas('reply', fn ($query) => $query->where('author_type', $client->getMorphClass())->where('author_id', $client->id))
            ->sum('size');

        return max(0, self::CLIENT_BYTES_PER_DAY - $used);
    }

    /**
     * Check the daily limit again just before saving, with the client locked, so that many messages
     * sent at once cannot pass it together. Call inside a database transaction.
     *
     * @param  list<array{name: string, path: string}>  $files
     */
    public static function holdDailyLimit(Client $client, array $files): void
    {
        Client::query()->whereKey($client->getKey())->lockForUpdate()->first();

        if (array_sum(array_map(fn (array $file): int => (int) @filesize($file['path']), $files)) > self::bytesLeftToday($client)) {
            throw ValidationException::withMessages(['files' => __('You sent many files today. Please try again tomorrow.')]);
        }
    }

    /**
     * Why a file cannot be taken, in words for the sender, or null when it is fine.
     */
    public static function problem(string $path, string $name): ?string
    {
        $name = self::cleanName($name);
        $type = self::TYPES[self::ending($name)] ?? null;

        if ($type === null) {
            return __(':file cannot be attached. Send pictures, PDF, text, ZIP or office files.', ['file' => $name]);
        }

        $size = (int) @filesize($path);

        if ($size === 0) {
            return __(':file is empty.', ['file' => $name]);
        }

        if ($size > self::maxBytes()) {
            return __(':file is too large. A file can be up to :size.', ['file' => $name, 'size' => Number::fileSize(self::maxBytes())]);
        }

        $matches = $type[1] === [] ? self::isText($path) : in_array((new finfo(FILEINFO_MIME_TYPE))->file($path), $type[1], true);

        return $matches ? null : __(':file is not what its name says, so it cannot be attached.', ['file' => $name]);
    }

    /**
     * Save checked files on a message. When one cannot be saved, none is kept.
     *
     * @param  list<array{name: string, path: string}>  $files
     *
     * @throws AttachmentsNotSaved
     */
    public static function store(TicketReply $reply, array $files): void
    {
        $saved = [];

        try {
            foreach (array_slice($files, 0, self::MAX_FILES) as $file) {
                $name = self::cleanName($file['name']);
                $type = self::TYPES[self::ending($name)] ?? throw new RuntimeException('This type of file cannot be attached.');
                $path = self::FOLDER.'/'.$reply->ticket_id.'/'.Str::random(40);
                $stream = fopen($file['path'], 'rb');

                try {
                    if ($stream === false || ! self::disk()->put($path, $stream)) {
                        throw new RuntimeException('A ticket attachment could not be saved. Check the free space and the permissions of storage/app/private.');
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                $saved[] = $path;

                $reply->attachments()->create(['name' => $name, 'path' => $path, 'mime' => $type[0], 'size' => self::disk()->size($path)]);
            }
        } catch (Throwable $exception) {
            self::disk()->delete($saved);

            throw new AttachmentsNotSaved($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Send a file of this ticket. A file of another ticket is "not found", like one that is gone.
     */
    public static function download(Ticket $ticket, TicketAttachment $attachment): StreamedResponse
    {
        abort_unless($attachment->reply?->ticket_id === $ticket->id && self::disk()->exists($attachment->path), 404);

        $response = self::disk()->response($attachment->path, null, [
            'Content-Type' => $attachment->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            // Whatever the file holds, it never runs as a page of this site.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);

        $fallback = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', Str::ascii($attachment->name))) ?: 'file';
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $attachment->isPicture() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $attachment->name,
            $fallback,
        ));

        return $response;
    }

    /**
     * Delete every file of these tickets from the disk. The rows go with their messages.
     *
     * @param  iterable<int>  $ticketIds
     */
    public static function deleteFiles(iterable $ticketIds): void
    {
        foreach ($ticketIds as $ticketId) {
            self::disk()->deleteDirectory(self::FOLDER.'/'.(int) $ticketId);
        }
    }

    /**
     * A file name that is safe to show and to send: no folders, no control characters, and none of
     * the characters that make "exe.gpj" read as "jpg.exe".
     */
    public static function cleanName(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/^.*[\/\\\\]/su', '', $name);
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}"]+/u', '', $name), " .\t");

        if (mb_strlen($name) > 120) {
            $ending = self::ending($name);
            $name = mb_substr($name, 0, 110).($ending !== '' && strlen($ending) < 9 ? '….'.$ending : '');
        }

        return $name === '' ? 'file' : $name;
    }

    private static function ending(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * Text has no zero bytes, except UTF-16 text, which starts with its own mark.
     */
    private static function isText(string $path): bool
    {
        $start = (string) file_get_contents($path, length: 65536);

        return ! str_contains($start, "\0") || str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF");
    }

    /**
     * Always private storage on this server, which has no web address.
     */
    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
