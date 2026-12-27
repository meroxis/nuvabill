<?php

namespace App\Tickets;

use Illuminate\Support\Str;
use Throwable;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Header\HeaderConsts;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\Message as MimeMessage;
use ZBateson\MailMimeParser\Message\IMessagePart;

/**
 * One received email, taken apart. Everything in it was written by the sender and can be made up.
 */
class InboundEmail
{
    /**
     * Pictures below this size inside the text are logos of a signature, not something to look at.
     */
    private const LOGO_BYTES = 15 * 1024;

    private const MAX_PARTS = 30;

    private readonly IMessage $message;

    private readonly string $head;

    public function __construct(public readonly string $source)
    {
        $this->message = MimeMessage::from($source, true);
        $this->head = Str::before(str_replace("\r\n", "\n", substr($source, 0, 262144)), "\n\n");
    }

    /**
     * The address it says it is from, in lower case. Null when there is not exactly one: then it is
     * not clear who wrote it.
     */
    public function from(): ?string
    {
        $headers = $this->message->getAllHeadersByName(HeaderConsts::FROM);
        $addresses = count($headers) === 1 && $headers[0] instanceof AddressHeader ? $headers[0]->getAddresses() : [];
        $email = count($addresses) === 1 ? mb_strtolower(trim($addresses[0]->getEmail())) : '';

        return $email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public function isTo(string $address): bool
    {
        foreach ([HeaderConsts::TO, HeaderConsts::CC] as $name) {
            foreach ($this->message->getAllHeadersByName($name) as $header) {
                foreach ($header instanceof AddressHeader ? $header->getAddresses() : [] as $to) {
                    if (mb_strtolower(trim($to->getEmail())) === mb_strtolower($address)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function subject(): string
    {
        return Str::limit(Str::squish(self::plain((string) $this->message->getSubject())), 187);
    }

    /**
     * The subject of a new ticket: without "Re:" and without the number of another ticket.
     */
    public function newSubject(): string
    {
        $subject = (string) preg_replace('/\[[^\[\]]{0,40}#\d+\]/u', '', $this->subject());

        do {
            $before = $subject;
            $subject = (string) preg_replace('/^\s*(re|fwd?|aw|wg|sv|rv|tr|ynt)\s*:\s*/iu', '', $subject);
        } while ($subject !== $before);

        return Str::squish($subject);
    }

    /**
     * The ticket number in the subject, such as "[Ticket #123456] ...".
     */
    public function ticketNumber(): ?string
    {
        return preg_match('/#(\d{4,12})\b/', $this->subject(), $match) === 1 ? $match[1] : null;
    }

    public function text(): string
    {
        return ReplyText::from($this->message->getTextContent(), $this->message->getHtmlContent());
    }

    /**
     * The headers that name earlier emails of the same conversation.
     */
    public function references(): string
    {
        return $this->header('References').' '.$this->header('In-Reply-To');
    }

    /**
     * Written by a machine: out-of-office notes, delivery failures, newsletters and the like.
     * Answering those can start two mail systems writing to each other without end.
     */
    public function isAutomatic(): bool
    {
        $submitted = strtolower($this->header('Auto-Submitted'));

        return ($submitted !== '' && ! str_starts_with($submitted, 'no'))
            || preg_match('/^(bulk|junk|list|auto_reply)$/i', $this->header('Precedence')) === 1
            || $this->header('X-Autoreply') !== '' || $this->header('X-Autorespond') !== ''
            || $this->header('List-Id') !== ''
            || str_replace(' ', '', $this->header('Return-Path')) === '<>'
            || preg_match('/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply)@/i', (string) $this->from()) === 1
            || str_starts_with(strtolower((string) $this->message->getContentType()), 'multipart/report');
    }

    /**
     * What makes this email itself: its Message-ID with the sender, or its whole source.
     */
    public function fingerprint(): string
    {
        $id = $this->header('Message-ID');

        return hash('sha256', $id !== '' ? $id.'|'.$this->from() : $this->source);
    }

    /**
     * Save the attached files in this folder. Logos, digital signatures and invitations are left out.
     *
     * @return list<array{name: string, path: string}>
     */
    public function saveFiles(string $folder): array
    {
        $files = [];

        foreach (array_slice($this->message->getAllAttachmentParts(), 0, self::MAX_PARTS) as $index => $part) {
            $type = strtolower($part->getContentType());

            if (in_array($type, ['application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature', 'text/calendar'], true)) {
                continue;
            }

            $path = $folder.DIRECTORY_SEPARATOR.$index;

            try {
                $part->saveContent($path);
            } catch (Throwable $exception) {
                report($exception);
            }

            if (is_file($path) && ! ($this->isInline($part, $type) && filesize($path) < self::LOGO_BYTES)) {
                $files[] = ['name' => self::fileName($part, $type), 'path' => $path];
            }
        }

        return $files;
    }

    private function isInline(IMessagePart $part, string $type): bool
    {
        return str_starts_with($type, 'image/') && ($part->getContentDisposition() === 'inline' || filled($part->getContentId()));
    }

    /**
     * Pictures pasted into the text often have no name.
     */
    private static function fileName(IMessagePart $part, string $type): string
    {
        $endings = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf', 'message/rfc822' => 'eml'];

        return self::plain((string) $part->getFilename()) ?: 'file'.(isset($endings[$type]) ? '.'.$endings[$type] : '');
    }

    /**
     * A header as it was sent, on one line. Every one of that name, when there are more.
     */
    private function header(string $name): string
    {
        preg_match_all('/^'.preg_quote($name, '/').'[ \t]*:((?:.*)(?:\n[ \t].*)*)/mi', $this->head, $matches);

        return trim((string) preg_replace('/\s+/', ' ', implode(' ', $matches[1])));
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', mb_scrub($text, 'UTF-8')));
    }
}
