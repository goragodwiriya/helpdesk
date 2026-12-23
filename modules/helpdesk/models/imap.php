<?php
/**
 * @filesource modules/helpdesk/models/imap.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Imap;

use Kotchasan\Language;

/**
 * อ่านกล่องเมลด้วย IMAP เท่าที่โมดูลนี้ต้องใช้
 *
 * เขียนเองแทน ext-imap เพราะโฮสต์จำนวนมากไม่มี และ PHP 8.4 แยกออกไปแล้ว ใช้เพียง openssl
 * ใบรับรองของเซิร์ฟเวอร์ถูกตรวจเสมอ (ยกเว้นเซิร์ฟเวอร์ในเครื่องเดียวกัน หรือ email_ssl_verify = false)
 * รหัสผ่านไม่ปรากฏในข้อความผิดพลาดหรือ log
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * เวลารอเซิร์ฟเวอร์แต่ละครั้ง (วินาที)
     */
    const TIMEOUT = 20;

    /**
     * ขนาดคำตอบที่ยอมรับต่อหนึ่งคำสั่ง (ไบต์) กันเซิร์ฟเวอร์ส่งข้อมูลไม่รู้จบ
     */
    const MAX_RESPONSE = 33554432;

    /**
     * @var resource|null
     */
    private $stream;

    /**
     * @var int
     */
    private $tag = 0;

    /**
     * UIDVALIDITY ของโฟลเดอร์ที่เปิดอยู่
     *
     * @var int
     */
    public $uidValidity = 0;

    /**
     * UIDNEXT ของโฟลเดอร์ที่เปิดอยู่
     *
     * @var int
     */
    public $uidNext = 0;

    /**
     * จำนวนอีเมลในโฟลเดอร์ที่เปิดอยู่
     *
     * @var int
     */
    public $exists = 0;

    /**
     * เชื่อมต่อ เข้าระบบ และเปิดโฟลเดอร์ ตามค่ากำหนดของโมดูล
     *
     * @throws \RuntimeException ข้อความพร้อมแสดงให้ผู้ดูแล
     *
     * @return static
     */
    public static function open()
    {
        $imap = new static();
        try {
            $imap->connect((string) self::$cfg->helpdesk_inbox_host, (int) self::$cfg->helpdesk_inbox_port, (string) self::$cfg->helpdesk_inbox_security);
            $imap->login((string) self::$cfg->helpdesk_inbox_username, (string) self::$cfg->helpdesk_inbox_password);
            $imap->select((string) self::$cfg->helpdesk_inbox_folder);
        } catch (\RuntimeException $e) {
            $imap->close();
            throw $e;
        }

        return $imap;
    }

    /**
     * ลองเชื่อมต่อ ข้อผิดพลาดของคลาสนี้เขียนไว้ให้ผู้ดูแลอ่าน
     *
     * @return array [ข้อผิดพลาด, จำนวนอีเมลในโฟลเดอร์]
     */
    public static function test()
    {
        try {
            $imap = static::open();
        } catch (\RuntimeException $e) {
            return [$e->getMessage(), 0];
        }
        $imap->close();

        return ['', $imap->exists];
    }

    /**
     * @param string $host
     * @param int $port
     * @param string $security ssl = เข้ารหัสตั้งแต่เริ่ม, tls = STARTTLS
     *
     * @return void
     */
    private function connect($host, $port, $security)
    {
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        $verify = \Kotchasan\Email::verifyServerCertificate($host);
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
            'peer_name' => $host,
            'SNI_enabled' => true
        ]]);
        $target = ($security === 'ssl' ? 'ssl' : 'tcp').'://'.(strpos($host, ':') === false ? $host : '['.$host.']').':'.$port;
        // ใบรับรองไม่ตรงชื่อเซิร์ฟเวอร์พบบ่อยในโฮสต์ร่วม บอกแยกจากต่อไม่ได้
        $certificate = false;
        set_error_handler(function ($number, $message) use (&$certificate) {
            $certificate = $certificate || stripos($message, 'certificate') !== false || stripos($message, 'did not match expected') !== false;

            return true;
        });
        $stream = stream_socket_client($target, $errno, $error, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        restore_error_handler();
        if (!$stream && $certificate) {
            throw new \RuntimeException(Language::get('The certificate of the mailbox server does not match this server name, use the name given by your mail provider'));
        }
        if (!$stream) {
            throw new \RuntimeException(Language::get('Unable to connect to the mailbox server, check the server name, port and security'));
        }
        stream_set_timeout($stream, self::TIMEOUT);
        $this->stream = $stream;

        $greeting = $this->line();
        if (!preg_match('/^\* (OK|PREAUTH)\b/i', $greeting)) {
            throw new \RuntimeException(Language::get('The server did not answer as an IMAP server'));
        }
        if ($security !== 'ssl') {
            $result = $this->command('STARTTLS', false);
            $crypto = false;
            // มีข้อมูลค้างก่อนเข้ารหัส = มีคนแทรกข้อความระหว่างทาง
            if ($result['ok'] && stream_get_meta_data($stream)['unread_bytes'] === 0) {
                $crypto = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            }
            // ไม่ส่งรหัสผ่านโดยไม่เข้ารหัส ยกเว้นเซิร์ฟเวอร์ในเครื่องเดียวกัน
            if (!$crypto && ($result['ok'] || !$local)) {
                throw new \RuntimeException(Language::get('Unable to make a secure connection to the mailbox server'));
            }
        }
    }

    /**
     * @param string $username
     * @param string $password
     *
     * @return void
     */
    private function login($username, $password)
    {
        $result = $this->command('LOGIN '.self::quote($username).' '.self::quote($password), false);
        if (!$result['ok']) {
            // ข้อความของเซิร์ฟเวอร์บอกสาเหตุได้ (เช่น ต้องใช้ App Password) แต่ต้องไม่มีรหัสผ่านติดมา
            $text = str_replace([$password, addcslashes($password, '"\\')], '***', $result['text']);
            throw new \RuntimeException(Language::get('The mailbox server refused the username or password').self::detail($text));
        }
    }

    /**
     * @param string $folder
     *
     * @return void
     */
    private function select($folder)
    {
        $folder = $folder === '' ? 'INBOX' : $folder;
        $name = preg_match('/^[\x20-\x25\x27-\x7e]+$/', $folder) ? $folder : mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
        $result = $this->command('SELECT '.self::quote($name), false);
        if (!$result['ok']) {
            throw new \RuntimeException(Language::get('The folder was not found in the mailbox').self::detail($result['text']));
        }
        foreach ($result['lines'] as $line) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $match)) {
                $this->uidValidity = (int) $match[1];
            } elseif (preg_match('/\[UIDNEXT (\d+)\]/i', $line, $match)) {
                $this->uidNext = (int) $match[1];
            } elseif (preg_match('/^\* (\d+) EXISTS/i', $line, $match)) {
                $this->exists = (int) $match[1];
            }
        }
        if ($this->uidNext === 0) {
            // เซิร์ฟเวอร์เก่าบางตัวไม่บอก UIDNEXT
            $uids = $this->exists > 0 ? $this->search('UID *') : [];
            $this->uidNext = empty($uids) ? 1 : max($uids) + 1;
        }
    }

    /**
     * UID ของอีเมลที่ตรงเงื่อนไข เรียงจากเก่าไปใหม่
     *
     * @param string $criteria
     *
     * @return array
     */
    public function search($criteria)
    {
        $uids = [];
        foreach ($this->command('UID SEARCH '.$criteria)['lines'] as $line) {
            if (preg_match('/^\* SEARCH((?: \d+)+)/i', $line, $match)) {
                $uids = array_merge($uids, array_map('intval', explode(' ', trim($match[1]))));
            }
        }
        sort($uids);

        return array_values(array_unique($uids));
    }

    /**
     * UID ของอีเมลที่ใหม่กว่า $uid
     *
     * @param int $uid
     *
     * @return array
     */
    public function newer($uid)
    {
        // n:* คืนอีเมลฉบับสุดท้ายเสมอแม้จะเก่ากว่า n
        return array_values(array_filter($this->search('UID '.((int) $uid + 1).':*'), function ($item) use ($uid) {
            return $item > $uid;
        }));
    }

    /**
     * ขนาดของอีเมล คืนค่า 0 ถ้าไม่มีแล้ว
     *
     * @param int $uid
     *
     * @return int
     */
    public function size($uid)
    {
        foreach ($this->command('UID FETCH '.(int) $uid.' (UID RFC822.SIZE)')['lines'] as $line) {
            if (preg_match('/RFC822\.SIZE (\d+)/i', $line, $match)) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    /**
     * อ่านอีเมลทั้งฉบับ หรือเฉพาะส่วนหัว โดยไม่เปลี่ยนสถานะเป็นอ่านแล้ว
     *
     * @param int $uid
     * @param bool $headerOnly
     *
     * @return string
     */
    public function fetch($uid, $headerOnly = false)
    {
        $result = $this->command('UID FETCH '.(int) $uid.' (UID BODY.PEEK['.($headerOnly ? 'HEADER' : '').'])');

        return empty($result['literals']) ? '' : $result['literals'][0];
    }

    /**
     * ทำเครื่องหมายว่าอ่านแล้ว
     *
     * @param int $uid
     *
     * @return void
     */
    public function seen($uid)
    {
        $this->command('UID STORE '.(int) $uid.' +FLAGS.SILENT (\\Seen)');
    }

    /**
     * @return void
     */
    public function close()
    {
        if ($this->stream) {
            @fwrite($this->stream, "ZZ LOGOUT\r\n");
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    /**
     * ส่งคำสั่งแล้วรออ่านคำตอบจนจบ
     *
     * @param string $command
     * @param bool $strict true = คำตอบ NO หรือ BAD เป็นข้อผิดพลาด
     *
     * @return array ok, text, lines, literals
     */
    private function command($command, $strict = true)
    {
        $tag = 'A'.(++$this->tag);
        // ค่าที่ไม่ใช่ ASCII ส่งเป็น literal: ส่งความยาว รอ + แล้วส่งข้อมูล
        $parts = preg_split('/(\{\d+\}\r\n)/', $tag.' '.$command, -1, PREG_SPLIT_DELIM_CAPTURE);
        $send = '';
        foreach ($parts as $part) {
            $send .= $part;
            if (preg_match('/^\{\d+\}\r\n$/', $part)) {
                $this->write($send);
                $send = '';
                if (strncmp($this->line(), '+', 1) !== 0) {
                    throw new \RuntimeException(Language::get('The server did not answer as an IMAP server'));
                }
            }
        }
        $this->write($send."\r\n");

        $lines = [];
        $literals = [];
        $total = 0;
        while (true) {
            $line = $this->line();
            while (preg_match('/\{(\d+)\}$/', $line, $match)) {
                $total += (int) $match[1];
                if ($total > self::MAX_RESPONSE) {
                    throw new \RuntimeException(Language::get('The server did not answer as an IMAP server'));
                }
                $literals[] = $this->read((int) $match[1]);
                $line = substr($line, 0, -strlen($match[0])).'""'.$this->line();
            }
            if (strncmp($line, $tag.' ', strlen($tag) + 1) === 0) {
                $ok = (bool) preg_match('/^'.$tag.' OK\b/i', $line);
                $text = trim((string) preg_replace('/^'.$tag.' (OK|NO|BAD)\s*/i', '', $line));
                if ($strict && !$ok) {
                    throw new \RuntimeException(Language::get('The mailbox server refused a command').self::detail($text));
                }

                return ['ok' => $ok, 'text' => $text, 'lines' => $lines, 'literals' => $literals];
            }
            $total += strlen($line);
            if ($total > self::MAX_RESPONSE) {
                throw new \RuntimeException(Language::get('The server did not answer as an IMAP server'));
            }
            $lines[] = $line;
        }
    }

    /**
     * @param string $data
     *
     * @return void
     */
    private function write($data)
    {
        while ($data !== '') {
            $length = @fwrite($this->stream, $data);
            if (!$length) {
                throw new \RuntimeException(Language::get('The connection to the mailbox server was lost'));
            }
            $data = (string) substr($data, $length);
        }
    }

    /**
     * อ่านหนึ่งบรรทัด (ไม่มี CRLF)
     *
     * @return string
     */
    private function line()
    {
        $result = '';
        do {
            $data = @fgets($this->stream, 65536);
            if ($data === false || strlen($result) > 4194304) {
                throw new \RuntimeException(Language::get('The connection to the mailbox server was lost'));
            }
            $result .= $data;
        } while (substr($data, -1) !== "\n");

        return rtrim($result, "\r\n");
    }

    /**
     * อ่านข้อมูลตามจำนวนไบต์
     *
     * @param int $length
     *
     * @return string
     */
    private function read($length)
    {
        $result = '';
        while (strlen($result) < $length) {
            $data = @fread($this->stream, min(65536, $length - strlen($result)));
            if ($data === false || $data === '') {
                throw new \RuntimeException(Language::get('The connection to the mailbox server was lost'));
            }
            $result .= $data;
        }

        return $result;
    }

    /**
     * ค่าที่ส่งในคำสั่ง
     *
     * @param string $value
     *
     * @return string
     */
    private static function quote($value)
    {
        if (preg_match('/^[\x20-\x7e]*$/', $value) && !preg_match('/\{\d+\}/', $value)) {
            return '"'.addcslashes($value, '"\\').'"';
        }

        return '{'.strlen($value)."}\r\n".$value;
    }

    /**
     * ข้อความจากเซิร์ฟเวอร์สำหรับต่อท้ายข้อผิดพลาด
     *
     * @param string $text
     *
     * @return string
     */
    private static function detail($text)
    {
        $text = trim((string) preg_replace('/[^\x20-\x7e]+/', ' ', $text));

        return $text === '' ? '' : ' ('.substr($text, 0, 200).')';
    }
}
