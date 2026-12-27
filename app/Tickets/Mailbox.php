<?php

namespace App\Tickets;

use App\Support\Demo;
use DateTimeInterface;
use DirectoryTree\ImapEngine\Connection\Tokens\Literal;
use DirectoryTree\ImapEngine\Connection\Tokens\QuotedString;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox as ImapMailbox;
use RuntimeException;
use Throwable;

/**
 * The inbox clients write to, read over IMAP. The connection is always encrypted and the server's
 * certificate is checked. Nothing is ever deleted: emails that became a ticket or a reply are only
 * marked as read.
 */
class Mailbox
{
    public const ENCRYPTIONS = ['ssl', 'starttls'];

    private ?ImapMailbox $connection = null;

    private ?FolderInterface $inbox = null;

    public static function isOn(): bool
    {
        return setting('tickets.mail') && filled(setting('tickets.mail_address')) && ! Demo::isEnabled();
    }

    /**
     * Sign in and open the inbox.
     *
     * @param  array{host: string, port: int, encryption: string, username: string, password: string}  $server
     * @return array{validity: int, last: int} The inbox's own number, and the last email in it.
     */
    public function open(array $server): array
    {
        $this->connection = new ImapMailbox([
            'host' => $server['host'],
            'port' => $server['port'],
            'encryption' => in_array($server['encryption'], self::ENCRYPTIONS, true) ? $server['encryption'] : 'ssl',
            'username' => $server['username'],
            'password' => $server['password'],
            'validate_cert' => true,
            'timeout' => 15,
        ]);

        // The mail server's own words are often empty or full of codes, so staff get what to check.
        try {
            $this->connection->connect();
        } catch (ImapCommandException $exception) {
            throw new RuntimeException(__('The mail server does not accept the username or password.'), previous: $exception);
        } catch (Throwable $exception) {
            throw new RuntimeException(__('No secure connection to :server. Check the server name, the port and that its certificate is valid for that name.', ['server' => $server['host'].':'.$server['port']]), previous: $exception);
        }

        $this->inbox = $this->connection->inbox();
        $status = $this->inbox->status();
        $this->inbox->select();

        return ['validity' => (int) ($status['UIDVALIDITY'] ?? 0), 'last' => max(0, (int) ($status['UIDNEXT'] ?? 1) - 1)];
    }

    /**
     * The numbers of the emails after this one, oldest first.
     *
     * @return list<int>
     */
    public function after(int $uid, int $limit): array
    {
        // "n:*" also gives the last email when nothing is newer, so older numbers are dropped.
        $uids = $this->inbox()->messages()->uid($uid + 1, INF)->uids()->filter(fn (int $found): bool => $found > $uid)->all();
        sort($uids);

        return array_slice($uids, 0, $limit);
    }

    /**
     * The oldest email its sender dated this day or later, or null when there is none.
     */
    public function firstSentSince(DateTimeInterface $day): ?int
    {
        return $this->inbox()->messages()->sentSince($day)->uids()->min();
    }

    /**
     * The first email the mail server received this day or later, or null when there is none.
     */
    public function firstReceivedSince(DateTimeInterface $day): ?int
    {
        return $this->inbox()->messages()->since($day)->uids()->min();
    }

    public function size(int $uid): int
    {
        $data = $this->connection?->connection()->size($uid)->first()?->tokenAt(3);

        return (int) $data?->lookup('RFC822.SIZE')?->value;
    }

    /**
     * The whole email exactly as it was received, which checking its signature needs.
     */
    public function source(int $uid): string
    {
        $data = $this->connection?->connection()->fetch(['BODY.PEEK[]'], $uid)->first()?->tokenAt(3);

        foreach ($data?->tokens() ?? [] as $token) {
            if ($token instanceof Literal || $token instanceof QuotedString) {
                return $token->value;
            }
        }

        throw new RuntimeException('The mail server did not send the email.');
    }

    public function markRead(int $uid): void
    {
        $this->inbox()->messages()->uid($uid)->markRead();
    }

    public function close(): void
    {
        $this->connection?->disconnect();
        $this->connection = $this->inbox = null;
    }

    private function inbox(): FolderInterface
    {
        return $this->inbox ?? throw new RuntimeException('The mailbox is not open.');
    }
}
