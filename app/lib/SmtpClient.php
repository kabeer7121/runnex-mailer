<?php
declare(strict_types=1);

final class SmtpException extends RuntimeException
{
    /** connect | auth | recipient | quota | rejected | transient */
    public string $kind;

    public function __construct(string $message, string $kind, int $code = 0)
    {
        parent::__construct($message, $code);
        $this->kind = $kind;
    }
}

/** Minimal dependency-free SMTP client (STARTTLS / SSL, AUTH LOGIN / PLAIN). */
final class SmtpClient
{
    /** @var resource|null */
    private $sock = null;
    private string $stage = 'connect';
    private array $authMethods = [];
    private bool $smtpUtf8 = false;
    private bool $lost = false;

    public function __construct(
        private string $host,
        private int $port,
        private string $secure = 'tls',
        private int $timeout = 25
    ) {
    }

    public function connect(): void
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $this->host]]);
        $remote = ($this->secure === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            $hint = $this->secure === 'ssl' && $this->port !== 465
                ? " Port {$this->port} usually expects STARTTLS, not SSL; pick STARTTLS or use port 465."
                : ' If port 587 is blocked by your host, try 465/SSL.';
            throw new SmtpException("Cannot connect to {$this->host}:{$this->port} – $errstr ($errno).$hint", 'connect');
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, $this->timeout);
        try {
            $this->expect([220]);
        } catch (SmtpException $e) {
            if ($this->secure !== 'ssl' && $this->port === 465 && $e->kind === 'connect') {
                throw new SmtpException("{$this->host}:465 sent no greeting. Port 465 uses SSL from the first byte; pick SSL for this port or use 587 with STARTTLS.", 'connect');
            }
            throw $e;
        }
        $this->ehlo();
        if ($this->secure === 'tls') {
            $this->cmd('STARTTLS', [220]);
            $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            if (!@stream_socket_enable_crypto($this->sock, true, $method)) {
                throw new SmtpException('TLS negotiation failed', 'connect');
            }
            $this->ehlo();
        }
    }

    private function ehlo(): void
    {
        $this->authMethods = [];
        $this->smtpUtf8 = false;
        try {
            $resp = $this->cmd('EHLO ' . helo_name(), [250]);
        } catch (SmtpException $e) {
            if (!in_array($e->getCode(), [500, 502], true)) throw $e;
            if ($this->secure === 'tls') {
                throw new SmtpException("{$this->host}:{$this->port} does not support EHLO, so STARTTLS is not available. Pick SSL on port 465 if the server offers it.", 'connect', $e->getCode());
            }
            $this->cmd('HELO ' . helo_name(), [250]);
            return;
        }
        foreach (preg_split('/\r?\n/', $resp) as $line) {
            $trimmed = trim($line);
            if (preg_match('/^250[ -]AUTH[ =](.+)$/i', $trimmed, $m)) {
                $this->authMethods = array_merge($this->authMethods, preg_split('/\s+/', strtoupper(trim($m[1]))));
            } elseif (preg_match('/^250[ -]SMTPUTF8\b/i', $trimmed)) {
                $this->smtpUtf8 = true;
            }
        }
    }

    public function auth(string $user, string $pass): void
    {
        $this->stage = 'auth';
        if (!$this->authMethods) {
            throw new SmtpException("{$this->host}:{$this->port} did not offer SMTP authentication. Check the host and port: some servers only allow login on 587 (STARTTLS) or 465 (SSL), and port 25 is usually for server-to-server mail.", 'auth');
        }
        if (!array_intersect(['PLAIN', 'LOGIN'], $this->authMethods)) {
            throw new SmtpException("{$this->host} only supports AUTH " . implode(', ', array_unique($this->authMethods)) . '; PLAIN or LOGIN is required.', 'auth');
        }
        if (in_array('PLAIN', $this->authMethods, true)) {
            try {
                $this->cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235]);
                return;
            } catch (SmtpException $e) {
                if ($e->getCode() !== 504 || !in_array('LOGIN', $this->authMethods, true)) throw $e;
            }
        }
        $this->cmd('AUTH LOGIN', [334]);
        $this->cmd(base64_encode($user), [334]);
        $this->cmd(base64_encode($pass), [235]);
    }

    /** Send a raw RFC 5322 message. Returns the final server response. */
    public function send(string $from, array $recipients, string $data): string
    {
        $this->stage = 'mail';
        $fromEnv = self::envelope($from);
        $rcptEnvs = array_map(static fn($r): string => self::envelope((string)$r), $recipients);
        $needsUtf8 = self::hasNonAscii($fromEnv);
        if (!$needsUtf8) {
            foreach ($rcptEnvs as $rcpt) {
                if (self::hasNonAscii($rcpt)) {
                    $needsUtf8 = true;
                    break;
                }
            }
        }
        if ($needsUtf8 && !$this->smtpUtf8) {
            throw new SmtpException("Server {$this->host} does not support UTF-8 envelope addresses (SMTPUTF8)", 'rejected');
        }
        try {
            $this->cmd('MAIL FROM:<' . $fromEnv . '>' . ($needsUtf8 ? ' SMTPUTF8' : ''), [250]);
            $this->stage = 'rcpt';
            foreach ($rcptEnvs as $rcpt) {
                $this->cmd('RCPT TO:<' . $rcpt . '>', [250, 251]);
            }
            $this->stage = 'data';
            $this->cmd('DATA', [354]);
        } catch (SmtpException $e) {
            $this->reset();
            throw $e;
        }
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        $data = str_replace("\n", "\r\n", $data);
        $data = preg_replace('/^\./m', '..', $data);
        $this->write($data . "\r\n.\r\n");
        $resp = $this->expect([250]);
        $this->stage = 'done';
        return $resp;
    }

    /** Abort the current transaction so the session can send the next message. */
    private function reset(): void
    {
        if (!$this->sock || $this->lost) return;
        try {
            $this->cmd('RSET', [250]);
        } catch (SmtpException $e) {
        }
    }

    private static function envelope(string $addr): string
    {
        $addr = trim($addr);
        if ($addr === '' || preg_match('/[\x00-\x20<>\x7f]/', $addr) || !str_contains($addr, '@')) {
            throw new SmtpException('Invalid envelope address: ' . substr(preg_replace('/[^\x21-\x7e]/', '?', $addr), 0, 100), 'rejected');
        }
        $at = strrpos($addr, '@');
        $local = substr($addr, 0, $at);
        $domain = substr($addr, $at + 1);
        if (self::hasNonAscii($domain) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 0);
            if ($ascii !== false && $ascii !== '') {
                $domain = $ascii;
            }
        }
        return $local . '@' . $domain;
    }

    private static function hasNonAscii(string $s): bool
    {
        return preg_match('/[^\x00-\x7f]/', $s) === 1;
    }

    public function quit(): void
    {
        if ($this->sock) {
            try {
                $this->write("QUIT\r\n");
            } catch (Throwable $e) {
            }
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    public function __destruct()
    {
        $this->quit();
    }

    private function cmd(string $line, array $ok): string
    {
        $this->write($line . "\r\n");
        return $this->expect($ok);
    }

    private function write(string $s): void
    {
        $len = strlen($s);
        $done = 0;
        while ($done < $len) {
            $n = @fwrite($this->sock, substr($s, $done, 8192));
            if ($n === false || $n === 0) {
                $this->lost = true;
                throw new SmtpException('Connection lost while writing', 'transient');
            }
            $done += $n;
        }
    }

    private function expect(array $ok): string
    {
        $resp = '';
        while (true) {
            $line = fgets($this->sock, 1024);
            if ($line === false) {
                $this->lost = true;
                $meta = stream_get_meta_data($this->sock);
                throw new SmtpException($meta['timed_out'] ? 'SMTP timeout' : 'SMTP connection closed', $this->stage === 'connect' ? 'connect' : 'transient');
            }
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, $ok, true)) {
            throw new SmtpException(trim($resp), $this->classify($code, $resp), $code);
        }
        return trim($resp);
    }

    private function classify(int $code, string $resp): string
    {
        $r = strtolower($resp);
        if ($this->stage === 'auth' || in_array($code, [530, 534, 535], true)) return 'auth';
        if (str_contains($r, '5.4.5') || str_contains($r, 'quota') || str_contains($r, 'sending limit') || str_contains($r, 'daily user sending')) return 'quota';
        if ($code >= 400 && $code < 500) return 'transient';
        if ($this->stage === 'rcpt') return 'recipient';
        if ($this->stage === 'connect') return 'connect';
        return 'rejected';
    }
}
