<?php

declare(strict_types=1);

/*
 * Minimal local SMTP capture server for verifying the real `smtp` mail
 * transport end to end without an external provider. Each accepted message is
 * written to --dir as a .eml file plus a .json envelope sidecar.
 */

$options = getopt('', ['host::', 'port::', 'dir::', 'help']);

if ($options === false) {
    fwrite(STDERR, 'Unable to parse options.'.PHP_EOL);
    exit(1);
}

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

$host = (string) ($options['host'] ?? '127.0.0.1');
$port = (int) ($options['port'] ?? 2526);
$dir = (string) ($options['dir'] ?? dirname(__DIR__).'/storage/logs/smtp-sink');

if ($port < 1 || $port > 65535) {
    fwrite(STDERR, 'ERROR: --port must be between 1 and 65535.'.PHP_EOL);
    exit(1);
}

if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
    fwrite(STDERR, "ERROR: cannot create capture directory {$dir}.".PHP_EOL);
    exit(1);
}

$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);

if ($server === false) {
    fwrite(STDERR, "ERROR: cannot listen on {$host}:{$port} - {$errstr} ({$errno}).".PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "SMTP sink listening on {$host}:{$port}, capturing to {$dir}".PHP_EOL);
fflush(STDOUT);

$sequence = 0;

while (true) {
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }

    stream_set_timeout($client, 30);
    $peer = (string) (stream_socket_get_name($client, true) ?: 'unknown');
    $sequence++;

    try {
        handleClient($client, $peer, $dir, $sequence, $sequence);
    } catch (Throwable $e) {
        fwrite(STDERR, "ERROR: connection from {$peer} failed - {$e->getMessage()}".PHP_EOL);
    } finally {
        fclose($client);
    }
}

/**
 * @param  resource  $client
 */
function handleClient($client, string $peer, string $dir, int $connectionId, int &$sequence): void
{
    sendLine($client, '220 huntbazaar-local-smtp ESMTP');

    $sender = '';
    $recipients = [];

    while (($line = fgets($client)) !== false) {
        $command = rtrim($line, "\r\n");
        $upper = strtoupper($command);

        if ($upper === '' || str_starts_with($upper, 'NOOP')) {
            sendLine($client, '250 OK');
        } elseif (str_starts_with($upper, 'EHLO') || str_starts_with($upper, 'HELO')) {
            sendLine($client, '250-huntbazaar-local-smtp');
            sendLine($client, '250-8BITMIME');
            sendLine($client, '250 SIZE 26214400');
        } elseif (str_starts_with($upper, 'MAIL FROM:')) {
            $sender = extractAddress(substr($command, strlen('MAIL FROM:')));
            $recipients = [];
            sendLine($client, '250 2.1.0 OK');
        } elseif (str_starts_with($upper, 'RCPT TO:')) {
            $recipients[] = extractAddress(substr($command, strlen('RCPT TO:')));
            sendLine($client, '250 2.1.5 OK');
        } elseif ($upper === 'DATA') {
            if ($recipients === []) {
                sendLine($client, '503 5.5.1 Need RCPT TO before DATA');

                continue;
            }

            sendLine($client, '354 End data with <CR><LF>.<CR><LF>');
            $content = readData($client);

            if ($content === null) {
                return;
            }

            $sequence++;
            $base = sprintf('%s/%s-%03d-%03d', $dir, gmdate('Ymd\THis\Z'), $connectionId, $sequence);
            $queueId = basename($base);
            file_put_contents($base.'.eml', $content);
            file_put_contents($base.'.json', json_encode([
                'queue_id' => $queueId,
                'peer' => $peer,
                'mail_from' => $sender,
                'rcpt_to' => $recipients,
                'received_at' => gmdate('c'),
                'bytes' => strlen($content),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);

            fwrite(STDOUT, sprintf(
                'Captured %s.eml from=<%s> to=<%s> bytes=%d'.PHP_EOL,
                $base,
                $sender,
                implode('>,<', $recipients),
                strlen($content),
            ));
            fflush(STDOUT);

            $sender = '';
            $recipients = [];
            sendLine($client, '250 2.0.0 OK queued as '.$queueId);
        } elseif ($upper === 'RSET') {
            $sender = '';
            $recipients = [];
            sendLine($client, '250 OK');
        } elseif ($upper === 'QUIT') {
            sendLine($client, '221 2.0.0 Bye');

            return;
        } else {
            sendLine($client, '502 5.5.2 Command not recognized');
        }
    }
}

/**
 * @param  resource  $client
 */
function readData($client): ?string
{
    $content = '';
    $maxBytes = 26_214_400;

    while (($line = fgets($client)) !== false) {
        $trimmed = rtrim($line, "\r\n");

        if ($trimmed === '.') {
            return $content;
        }

        if (str_starts_with($line, '.')) {
            $line = substr($line, 1);
        }

        $content .= $line;

        if (strlen($content) > $maxBytes) {
            return null;
        }
    }

    return null;
}

/**
 * @param  resource  $client
 */
function sendLine($client, string $line): void
{
    fwrite($client, $line."\r\n");
    fflush($client);
}

function extractAddress(string $value): string
{
    if (preg_match('/<([^>]*)>/', $value, $matches) === 1) {
        return trim($matches[1]);
    }

    $parts = explode(' ', trim($value), 2);

    return trim($parts[0]);
}

function printUsage(): void
{
    fwrite(STDOUT, <<<'TXT'
Usage: php scripts/smtp-sink.php [--host=127.0.0.1] [--port=2526] [--dir=storage/logs/smtp-sink]

Local SMTP capture server for verifying the `smtp` mail transport. Accepts
plain SMTP (no AUTH/TLS), writes each message to <dir>/*.eml with a matching
*.json envelope sidecar, and logs captured messages to stdout. Do not use it
as a production mail server.

TXT);
}
