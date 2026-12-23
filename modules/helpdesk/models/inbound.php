<?php
/**
 * @filesource modules/helpdesk/models/inbound.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Inbound;

use Kotchasan\Database\Sql;
use Kotchasan\Language;
use Kotchasan\Text;

/**
 * รับอีเมลจากกล่องเมลเข้า Ticket (modules/helpdesk/cron.php เรียก)
 *
 * การตอบกลับต้องมีครบสองอย่าง
 * - รหัสอ้างอิงของ Ticket ที่ลงลายเซ็นไว้ (อยู่ในอีเมลที่ระบบส่งให้ผู้แจ้งเท่านั้น)
 * - ส่งจากที่อยู่ของผู้แจ้งคนนั้น
 * อีเมลที่ไม่เข้าเงื่อนไขไม่ถูกลบ ยังอยู่ในกล่องเมลเป็นยังไม่ได้อ่าน และแสดงเหตุผลในหน้าตั้งค่า
 *
 * ทุกฉบับมีแถวในตาราง helpdesk_mail และบันทึก Ticket ใน transaction เดียวกับแถวนั้น
 * อีเมลฉบับเดียวกันจึงเข้า Ticket ได้ครั้งเดียว แม้งานหยุดกลางคัน
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * ผู้ที่เปิด Ticket ใหม่ทางอีเมลได้ (helpdesk_inbox_new)
     */
    const NEW_NONE = 0;
    const NEW_MEMBER = 1;
    const NEW_ANYONE = 2;

    /**
     * ขนาดอีเมลสูงสุด (ไบต์) และจำนวนไฟล์แนบ
     */
    const MAX_BYTES = 15728640;
    const MAX_FILES = 10;

    /**
     * ความยาวข้อความสูงสุด (ตัวอักษร)
     */
    const MAX_TEXT = 15000;

    /**
     * จำนวนที่รับได้: ตอบกลับต่อ Ticket ต่อชั่วโมง · Ticket ใหม่ต่อวัน ต่อสมาชิก ต่อที่อยู่ และรวมของผู้ที่ไม่ใช่สมาชิก
     */
    const REPLIES_PER_HOUR = 10;
    const NEW_PER_MEMBER = 10;
    const NEW_PER_GUEST = 5;
    const NEW_GUEST_TOTAL = 50;

    /**
     * จำนวนอีเมลและเวลา (วินาที) ต่อการทำงานหนึ่งรอบ ที่เหลือทำต่อรอบหน้า
     */
    const PER_RUN = 50;
    const RUN_SECONDS = 240;

    /**
     * ฐานข้อมูลมีตารางและคอลัมน์ของส่วนนี้แล้วหรือยัง (อัปเดตไฟล์แล้วแต่ยังไม่ได้ปรับรุ่น)
     *
     * @return bool
     */
    public static function ready()
    {
        return isset(self::$cfg->helpdesk_inbox);
    }

    /**
     * ผู้แจ้งตอบกลับทางอีเมลได้หรือไม่
     *
     * @return bool
     */
    public static function enabled()
    {
        return self::ready()
            && !empty(self::$cfg->helpdesk_inbox)
            && (string) (self::$cfg->password_key ?? '') !== ''
            && \Kotchasan\Validator::email((string) self::$cfg->helpdesk_inbox_address);
    }

    /**
     * ไฟล์กันงานทำซ้อนกัน และเก็บผลของรอบล่าสุด
     *
     * @return string
     */
    public static function lockFile()
    {
        return ROOT_PATH.DATA_FOLDER.'helpdesk-inbox.lock';
    }

    /**
     * คอลัมน์ชื่อผู้แจ้งสำหรับ query ที่ join ตาราง user เป็น C
     *
     * @return mixed
     */
    public static function customerColumn()
    {
        return self::ready() ? Sql::create('COALESCE(C.`name`, R.`guest_name`) AS `customer`') : 'C.name customer';
    }

    /**
     * รหัสอ้างอิงของ Ticket ผูกกับผู้แจ้ง เดาไม่ได้ (128 บิต)
     *
     * @param int $helpdesk_id
     * @param int $customer_id
     * @param string $guest_email
     *
     * @return string
     */
    public static function reference($helpdesk_id, $customer_id, $guest_email)
    {
        $key = hash_hmac('sha256', 'helpdesk mail reference', (string) self::$cfg->password_key, true);
        $data = (int) $helpdesk_id.'|'.(int) $customer_id.'|'.((int) $customer_id > 0 ? '' : strtolower($guest_email));

        return 'hd-'.(int) $helpdesk_id.'-'.substr(hash_hmac('sha256', $data, $key), 0, 32);
    }

    /**
     * หา Ticket จากรหัสอ้างอิงในอีเมล (หัว In-Reply-To และ References ก่อน แล้วจึงข้อความที่อ้างถึง)
     *
     * @param string $text
     *
     * @return object|null
     */
    public static function findTicket($text)
    {
        if ((string) (self::$cfg->password_key ?? '') === '' || !preg_match_all('/\bhd-(\d{1,10})-([0-9a-f]{32})(?![0-9a-f])/', $text, $matches, PREG_SET_ORDER)) {
            return null;
        }
        foreach (array_slice($matches, 0, 20) as $match) {
            $ticket = \Kotchasan\Model::createQuery()
                ->select('R.id', 'R.ticket_no', 'R.status', 'R.customer_id', 'R.guest_email', 'U.username', 'U.active')
                ->from('helpdesk R')
                ->join('user U', [['U.id', 'R.customer_id']], 'LEFT')
                ->where([['R.id', (int) $match[1]]])
                ->first();
            if ($ticket && hash_equals(self::reference($ticket->id, $ticket->customer_id, $ticket->guest_email), $match[0])) {
                return $ticket;
            }
        }

        return null;
    }

    /**
     * อ่านกล่องเมลหนึ่งรอบ
     *
     * @throws \RuntimeException เชื่อมต่อกล่องเมลไม่ได้
     *
     * @return array [ผลลัพธ์ => จำนวน]
     */
    public static function run()
    {
        $started = time();
        $counts = [];
        $imap = \Helpdesk\Imap\Model::open();
        try {
            $mailbox = self::mailbox();
            foreach (self::pending($imap, $mailbox) as $uid) {
                if (array_sum($counts) >= self::PER_RUN || time() - $started > self::RUN_SECONDS) {
                    break;
                }
                $result = self::receive($imap, $mailbox, $uid);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            }
        } finally {
            $imap->close();
        }

        return $counts;
    }

    /**
     * รหัสของกล่องเมลที่ตั้งค่าไว้ เปลี่ยนกล่องแล้วเริ่มนับใหม่
     *
     * @return string
     */
    private static function mailbox()
    {
        return sha1(implode("\n", [self::$cfg->helpdesk_inbox_host, self::$cfg->helpdesk_inbox_username, self::$cfg->helpdesk_inbox_folder]));
    }

    /**
     * UID ที่ยังไม่ได้อ่าน
     *
     * @param \Helpdesk\Imap\Model $imap
     * @param string $mailbox
     *
     * @return array
     */
    private static function pending($imap, $mailbox)
    {
        $last = self::row([['mailbox', $mailbox], ['uid_validity', $imap->uidValidity]], 'uid');
        if (!$last) {
            // เปิดใช้ครั้งแรก เริ่มจากอีเมลที่มาหลังจากนี้ ไม่ดึงอีเมลเก่าทั้งกล่องเข้ามา
            $start = $imap->uidNext - 1;
            $before = self::row([['mailbox', $mailbox]], 'id');
            if ($before) {
                // เซิร์ฟเวอร์ออกเลข UID ใหม่ทั้งกล่อง อ่านย้อนตั้งแต่ครั้งสุดท้าย ฉบับที่รับแล้วถูกข้ามด้วย message_key
                $since = $imap->search('SINCE '.date('j-M-Y', strtotime($before->created_at) - 86400));
                $start = empty($since) ? $start : $since[0] - 1;
            }
            \Kotchasan\DB::create()->insert('helpdesk_mail', [
                'mailbox' => $mailbox,
                'uid_validity' => $imap->uidValidity,
                'uid' => $start,
                'result' => 'start',
                'created_at' => date('Y-m-d H:i:s')
            ]);

            return $imap->newer($start);
        }
        // ฉบับที่ค้างจากรอบก่อน (งานหยุดกลางคัน) ก่อนฉบับใหม่
        $retry = \Kotchasan\Model::createQuery()
            ->select('uid')
            ->from('helpdesk_mail')
            ->where([['mailbox', $mailbox], ['uid_validity', $imap->uidValidity], ['result', 'processing']])
            ->orderBy('uid')
            ->fetchAll(true);

        return array_merge(array_map(fn($item) => (int) $item['uid'], $retry), $imap->newer((int) $last->uid));
    }

    /**
     * แถวล่าสุดของ helpdesk_mail
     *
     * @param array $where
     * @param string $order
     *
     * @return object|null
     */
    private static function row(array $where, $order)
    {
        return \Kotchasan\Model::createQuery()
            ->select('id', 'uid', 'attempts', 'created_at')
            ->from('helpdesk_mail')
            ->where($where)
            ->orderBy($order, 'DESC')
            ->first();
    }

    /**
     * รับอีเมลหนึ่งฉบับ
     *
     * @param \Helpdesk\Imap\Model $imap
     * @param string $mailbox
     * @param int $uid
     *
     * @return string ผลลัพธ์
     */
    private static function receive($imap, $mailbox, $uid)
    {
        $db = \Kotchasan\DB::create();
        // จองแถวไว้ก่อน ฉบับที่ทำให้งานล้มทุกครั้งจะถูกข้ามหลังลองครบสองครั้ง ไม่ขวางฉบับอื่น
        $key = [['mailbox', $mailbox], ['uid_validity', $imap->uidValidity], ['uid', $uid]];
        $row = self::row($key, 'id');
        if ($row) {
            $id = (int) $row->id;
            if ((int) $row->attempts >= 2) {
                $db->update('helpdesk_mail', ['id', $id], ['result' => 'error']);

                return 'error';
            }
            $db->update('helpdesk_mail', ['id', $id], ['attempts' => (int) $row->attempts + 1]);
        } else {
            $id = (int) $db->insert('helpdesk_mail', [
                'mailbox' => $mailbox,
                'uid_validity' => $imap->uidValidity,
                'uid' => $uid,
                'attempts' => 1,
                'result' => 'processing',
                'created_at' => date('Y-m-d H:i:s')
            ]);
        }

        $size = $imap->size($uid);
        $tooLarge = $size > self::MAX_BYTES;
        $raw = $size > 0 ? $imap->fetch($uid, $tooLarge) : '';
        if ($raw === '') {
            // ถูกลบหรือย้ายไปก่อนอ่าน
            $db->update('helpdesk_mail', ['id', $id], ['result' => 'gone']);

            return 'gone';
        }
        $result = self::process($id, $raw, $tooLarge);
        if (in_array($result, ['reply', 'new', 'auto'], true)) {
            try {
                $imap->seen($uid);
            } catch (\RuntimeException $e) {
                // เปิดกล่องแบบอ่านอย่างเดียวได้ ผลของอีเมลบันทึกแล้ว
            }
        }

        return $result;
    }

    /**
     * ตรวจและบันทึกอีเมลหนึ่งฉบับ แล้วแจ้งเตือน
     *
     * @param int $id แถวใน helpdesk_mail
     * @param string $raw
     * @param bool $tooLarge true = มีเฉพาะส่วนหัว
     *
     * @return string
     */
    public static function process($id, $raw, $tooLarge = false)
    {
        $db = \Kotchasan\DB::create();
        $saved = ['result' => 'error', 'helpdesk_id' => 0, 'status_id' => 0, 'notify' => null];
        $update = ['result' => 'error'];
        try {
            $mail = new \Helpdesk\Mime\Model($raw);
            list($from, $name) = $mail->from();
            $update['sender'] = mb_substr($from !== '' ? $from : Text::topic(\Helpdesk\Mime\Model::decode($mail->header('from'))), 0, 190);
            $update['subject'] = mb_substr(Text::topic($mail->subject()), 0, 150);
            $key = hash('sha256', $mail->header('message-id') === '' ? $raw : strtolower($mail->header('message-id'))."\n".$from);

            for ($i = 0; $i < 2; $i++) {
                $db->beginTransaction();
                try {
                    if (self::row([['message_key', $key]], 'id')) {
                        $saved['result'] = 'duplicate';
                        $key = null;
                    } else {
                        $saved = array_merge($saved, self::handle($mail, $from, $name, $tooLarge));
                    }
                    $db->update('helpdesk_mail', ['id', $id], array_merge($update, [
                        'message_key' => $key,
                        'result' => $saved['result'],
                        'helpdesk_id' => $saved['helpdesk_id'],
                        'status_id' => $saved['status_id']
                    ]));
                    $db->commit();
                    break;
                } catch (\Throwable $e) {
                    $db->rollback();
                    if ($saved['status_id'] > 0) {
                        \Helpdesk\Attachment\Model::remove($saved['status_id']);
                    }
                    $saved = ['result' => 'error', 'helpdesk_id' => 0, 'status_id' => 0, 'notify' => null];
                    if ($i === 1) {
                        throw $e;
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('helpdesk: cannot save an incoming email: '.$e->getMessage());
            $db->update('helpdesk_mail', ['id', $id], $update);

            return 'error';
        }

        if ($saved['notify'] !== null) {
            // บันทึกแล้ว แจ้งเตือนไม่สำเร็จต้องไม่ทำให้รับซ้ำ
            try {
                \Helpdesk\Email\Model::send($saved['helpdesk_id'], $saved['status_id'], $saved['notify'] === 'note' ? 1 : 0, $saved['notify'] === 'new', true);
            } catch (\Throwable $e) {
                error_log('helpdesk: cannot send a notification: '.$e->getMessage());
            }
        }

        return $saved['result'];
    }

    /**
     * ตัดสินว่าอีเมลนี้เข้า Ticket ไหน
     *
     * @param \Helpdesk\Mime\Model $mail
     * @param string $from
     * @param string $name
     * @param bool $tooLarge
     *
     * @return array
     */
    private static function handle($mail, $from, $name, $tooLarge)
    {
        if ($from === '') {
            return ['result' => 'hold_sender'];
        }
        if (self::isAutomatic($mail, $from)) {
            return ['result' => 'auto'];
        }
        // กล่องเมลตรวจแล้วว่าโดเมนของผู้ส่งไม่ได้ส่งฉบับนี้ (หัวตัวบนสุดเป็นของเซิร์ฟเวอร์ที่รับ)
        if (preg_match('/\bdmarc=fail\b/i', $mail->header('authentication-results'))) {
            return ['result' => 'hold_auth'];
        }

        $ticket = self::findTicket($mail->header('in-reply-to').' '.$mail->header('references').' '.$mail->text);
        if ($ticket) {
            $owner = (int) $ticket->customer_id > 0 ? (empty($ticket->active) ? '' : $ticket->username) : $ticket->guest_email;
            $recent = self::count([['helpdesk_id', (int) $ticket->id], ['result', '!=', 'new']], 3600);
            if ($recent >= self::REPLIES_PER_HOUR) {
                return ['result' => 'hold_limit'];
            }
            if ($owner === '' || strcasecmp($owner, $from) !== 0) {
                return self::note($ticket, 'hold_other', Language::replace('An email about this ticket came from %s, which is not the address of the customer. It was not added, please check the mailbox.', $from));
            }
            if ($tooLarge) {
                return self::note($ticket, 'hold_size', Language::get('The customer sent an email that is too large. It was not added, please check the mailbox.'));
            }

            return self::reply($ticket, $mail);
        }

        return self::create($mail, $from, $name, $tooLarge);
    }

    /**
     * เพิ่มข้อความของผู้แจ้งใน Ticket เดิม
     *
     * @param object $ticket
     * @param \Helpdesk\Mime\Model $mail
     *
     * @return array
     */
    private static function reply($ticket, $mail)
    {
        $text = self::stripQuote($mail->text);
        if ($text === '' && empty($mail->files)) {
            return ['result' => 'hold_empty'];
        }
        $db = \Kotchasan\DB::create();
        $now = date('Y-m-d H:i:s');
        $status_id = (int) $db->insert('helpdesk_status', [
            'helpdesk_id' => (int) $ticket->id,
            'comment' => '',
            'agent_id' => 0,
            'member_id' => (int) $ticket->customer_id,
            'created_at' => $now,
            'private' => 0
        ]);
        $db->update('helpdesk_status', ['id', $status_id], ['comment' => self::message($text, self::attach($status_id, $mail->files))]);
        $update = ['updated_at' => $now];
        if ((int) $ticket->status === (int) self::$cfg->helpdesk_closed_status) {
            $update['status'] = (int) self::$cfg->helpdesk_reopened_status;
        }
        $db->update('helpdesk', ['id', (int) $ticket->id], $update);
        \Index\Log\Model::add($ticket->id, 'helpdesk', 'Reply', 'Reply from email : '.$ticket->ticket_no, (int) $ticket->customer_id);

        return ['result' => 'reply', 'helpdesk_id' => (int) $ticket->id, 'status_id' => $status_id, 'notify' => 'reply'];
    }

    /**
     * ข้อความภายในถึงเจ้าหน้าที่ เรื่องอีเมลของ Ticket นี้ที่ไม่ได้รับเข้ามา
     *
     * @param object $ticket
     * @param string $result
     * @param string $text
     *
     * @return array
     */
    private static function note($ticket, $result, $text)
    {
        $status_id = (int) \Kotchasan\DB::create()->insert('helpdesk_status', [
            'helpdesk_id' => (int) $ticket->id,
            'comment' => Text::textarea($text),
            'agent_id' => 0,
            'member_id' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'private' => 1
        ]);

        return ['result' => $result, 'helpdesk_id' => (int) $ticket->id, 'status_id' => $status_id, 'notify' => 'note'];
    }

    /**
     * เปิด Ticket ใหม่ ตามที่ตั้งค่าไว้
     *
     * @param \Helpdesk\Mime\Model $mail
     * @param string $from
     * @param string $name
     * @param bool $tooLarge
     *
     * @return array
     */
    private static function create($mail, $from, $name, $tooLarge)
    {
        $allow = (int) self::$cfg->helpdesk_inbox_new;
        if ($allow === self::NEW_NONE) {
            return ['result' => 'hold_new'];
        }
        $user = \Kotchasan\Model::createQuery()
            ->select('id', 'username', 'status', 'permission', 'active')
            ->from('user')
            ->where([['username', $from]])
            ->first();
        if ($user && strcasecmp($user->username, $from) !== 0) {
            // ฐานข้อมูลเทียบแบบไม่สนตัวอักษรที่คล้ายกัน
            $user = null;
        }
        if ($user ? empty($user->active) : $allow !== self::NEW_ANYONE) {
            return ['result' => 'hold_new'];
        }
        if ($user && ((int) $user->status === 1 || preg_match('/,(can_manage_helpdesk|helpdesk_agent),/', (string) $user->permission))) {
            // เจ้าหน้าที่ตอบอีเมลแจ้งเตือนมาที่กล่องนี้ อาจเป็นข้อความภายใน
            return ['result' => 'hold_staff'];
        }
        if ($tooLarge) {
            return ['result' => 'hold_size'];
        }
        $text = trim($mail->text);
        if ($text === '' && empty($mail->files)) {
            return ['result' => 'hold_empty'];
        }
        $limited = self::count([['sender', $from], ['result', 'new']], 86400) >= ($user ? self::NEW_PER_MEMBER : self::NEW_PER_GUEST);
        if (!$limited && !$user) {
            $limited = self::guestTickets() >= self::NEW_GUEST_TOTAL;
        }
        if ($limited) {
            return ['result' => 'hold_limit'];
        }
        $category = \Helpdesk\Category\Model::all('category');
        $priority = \Helpdesk\Category\Model::all('ticketpriority');

        $now = date('Y-m-d H:i:s');
        $days = (int) self::$cfg->helpdesk_sla_days;
        $subject = mb_substr(Text::topic($mail->subject()), 0, 150);
        $guest = trim(mb_substr(Text::topic($name), 0, 100));
        $save = [
            'customer_id' => $user ? (int) $user->id : 0,
            'agent_id' => 0,
            'ticket_no' => \Index\Number\Model::get(0, self::$cfg->helpdesk_no, 'helpdesk', 'ticket_no', self::$cfg->helpdesk_prefix),
            'category' => empty($category) ? '' : (string) $category[0]['category_id'],
            'priority' => empty($priority) ? '' : (string) $priority[0]['category_id'],
            'subject' => $subject === '' ? Language::get('(no subject)') : $subject,
            'detail' => '',
            'status' => (int) self::$cfg->helpdesk_first_status,
            'due_date' => $days > 0 ? date('Y-m-d', strtotime('+'.$days.' day')) : null,
            'created_at' => $now,
            'updated_at' => $now,
            'guest_name' => $user ? '' : ($guest === '' ? mb_substr($from, 0, 100) : $guest),
            'guest_email' => $user ? '' : $from
        ];
        list($helpdesk_id, $status_id) = \Helpdesk\Receive\Model::createTicket($save, 0);
        $db = \Kotchasan\DB::create();
        $db->update('helpdesk', ['id', $helpdesk_id], ['detail' => self::message($text, self::attach($status_id, $mail->files))]);
        $db->insert('helpdesk_status', [
            'helpdesk_id' => $helpdesk_id,
            'comment' => Text::textarea(Language::replace('Opened by an email from %s. The sender was not verified by logging in, please check before giving personal information.', $from)),
            'agent_id' => 0,
            'member_id' => 0,
            'created_at' => $now,
            'private' => 1
        ]);
        \Index\Log\Model::add($helpdesk_id, 'helpdesk', 'Save', 'New Ticket from email : '.$save['ticket_no'], $save['customer_id']);

        return ['result' => 'new', 'helpdesk_id' => $helpdesk_id, 'status_id' => $status_id, 'notify' => 'new'];
    }

    /**
     * จำนวนอีเมลที่ตรงเงื่อนไขในช่วงเวลาที่ผ่านมา
     *
     * @param array $where
     * @param int $seconds
     *
     * @return int
     */
    private static function count(array $where, $seconds)
    {
        $where[] = ['created_at', '>', date('Y-m-d H:i:s', time() - $seconds)];
        $row = \Kotchasan\Model::createQuery()
            ->select(Sql::COUNT('id', 'count'))
            ->from('helpdesk_mail')
            ->where($where)
            ->first();

        return $row ? (int) $row->count : 0;
    }

    /**
     * จำนวน Ticket ของผู้ที่ไม่ใช่สมาชิกใน 24 ชั่วโมง
     *
     * @return int
     */
    private static function guestTickets()
    {
        $row = \Kotchasan\Model::createQuery()
            ->select(Sql::COUNT('id', 'count'))
            ->from('helpdesk')
            ->where([['guest_email', '!=', ''], ['created_at', '>', date('Y-m-d H:i:s', time() - 86400)]])
            ->first();

        return $row ? (int) $row->count : 0;
    }

    /**
     * เก็บไฟล์แนบ คืนค่าชื่อไฟล์ที่ไม่ได้รับ
     *
     * @param int $status_id
     * @param array $files
     *
     * @return array
     */
    private static function attach($status_id, array $files)
    {
        $rejected = [];
        $count = 0;
        foreach ($files as $file) {
            // รูปเล็กที่ฝังในข้อความคือโลโก้หรือไอคอนในลายเซ็น
            if ($file['inline'] && strlen($file['data']) < 15360) {
                continue;
            }
            if ($count < self::MAX_FILES && \Helpdesk\Attachment\Model::store($status_id, $file['name'], $file['data'])) {
                $count++;
            } else {
                $rejected[] = mb_substr($file['name'], 0, 100);
            }
        }

        return $rejected;
    }

    /**
     * ข้อความที่เก็บลง Ticket
     *
     * @param string $text
     * @param array $rejected ชื่อไฟล์ที่ไม่ได้รับ
     *
     * @return string
     */
    private static function message($text, array $rejected)
    {
        // [img] ทำให้เจ้าหน้าที่โหลดรูปจากเว็บของผู้ส่ง
        $text = str_ireplace(['[img', '[/img'], ['[ img', '[ /img'], $text);
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT)."\n…";
        }
        if ($text === '') {
            $text = Language::get('(no message)');
        }
        if (!empty($rejected)) {
            $more = count($rejected) - 10;
            $text .= "\n\n".Language::get('Files that were not accepted').': '.implode(', ', array_slice($rejected, 0, 10)).($more > 0 ? ' +'.$more : '');
        }
        $result = Text::textarea($text);
        if (strlen($result) > 65000) {
            // คอลัมน์ TEXT เก็บได้ 65535 ไบต์ ไม่ตัดกลาง entity
            $result = (string) preg_replace('/&[^;\s]{0,8}$/', '', mb_strcut($result, 0, 65000, 'UTF-8'));
        }

        return $result;
    }

    /**
     * อีเมลที่โปรแกรมส่งเอง (ตอบอัตโนมัติ แจ้งส่งไม่ถึง จดหมายข่าว) หรือที่ระบบนี้ส่งออกไป
     *
     * @param \Helpdesk\Mime\Model $mail
     * @param string $from
     *
     * @return bool
     */
    private static function isAutomatic($mail, $from)
    {
        foreach ([self::$cfg->helpdesk_inbox_address, self::$cfg->noreply_email] as $own) {
            if (strcasecmp((string) $own, $from) === 0) {
                return true;
            }
        }
        $submitted = strtolower($mail->header('auto-submitted'));
        if ($submitted !== '' && strncmp($submitted, 'no', 2) !== 0) {
            return true;
        }
        if (preg_match('/^(bulk|junk|list|auto[_-]?reply)\b/i', $mail->header('precedence'))) {
            return true;
        }
        foreach (['x-autoreply', 'x-autorespond', 'x-autoresponder', 'x-auto-reply', 'list-id', 'list-unsubscribe', 'x-failed-recipients'] as $name) {
            if (isset($mail->headers[$name])) {
                return true;
            }
        }
        if (preg_match('/^\s*yes\b/i', $mail->header('x-spam-flag')) || preg_match('/^\s*yes\b/i', $mail->header('x-spam-status'))) {
            return true;
        }
        if (trim($mail->header('return-path')) === '<>' || preg_match('/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply)@/i', $from)) {
            return true;
        }
        if (preg_match('#^\s*multipart/report\b#i', $mail->header('content-type'))) {
            return true;
        }

        return (bool) preg_match('/^(auto(matic)?[ -]?(reply|response)|out of (the )?office|ตอบกลับอัตโนมัติ|การตอบกลับอัตโนมัติ|ข้อความตอบกลับอัตโนมัติ|ไม่อยู่ที่สำนักงาน)/iu', $mail->subject());
    }

    /**
     * ตัดข้อความเดิมที่อ้างถึงและลายเซ็นออกจากการตอบกลับ
     *
     * @param string $text
     *
     * @return string
     */
    public static function stripQuote($text)
    {
        $text = trim((string) preg_replace('/[ \t]+$/m', '', str_replace(["\r\n", "\r"], "\n", $text)));
        $marks = [
            // ข้อความ "ตอบเหนือบรรทัดนี้" ของระบบ
            '/^[^\n]*##- .*$/mu',
            '/^[^\n]*\[ref:hd-/mu',
            '/^[>\s*]*-{2,}\s*(Original Message|Forwarded message|Reply message|ข้อความต้นฉบับ|ข้อความเดิม|ข้อความที่ส่งต่อ)\s*-{2,}/miu',
            // Gmail, Apple Mail, Thunderbird: "On ... wrote:" ตัดขึ้นบรรทัดใหม่ได้
            '/^\*?On [^\n]{4,300}(\n[^\n]{0,300}){0,2}\bwrote:\*?$/mu',
            '/^\*?(เมื่อ|ในวันที่|วันที่|วันศุกร์|วันเสาร์|วันอาทิตย์|วันจันทร์|วันอังคาร|วันพุธ|วันพฤหัส)[^\n]{4,300}(\n[^\n]{0,300}){0,2}(เขียนว่า|ได้เขียน|เขียน)\s*:?\*?$/mu',
            // ภาษาอื่น: บรรทัดที่มีที่อยู่ใน < > และจบด้วย :
            '/^[^\n]{4,300}<[^<>\s@]+@[^<>\s]+>[^\n]{0,40}:$/mu',
            // Outlook
            '/^_{5,}\n+(?=\*?(From|จาก)\b)/miu',
            '/^[>\s]*\*?(From|จาก)\s*:\*?[^\n]+\n+[>\s]*\*?(Sent|Date|To|ส่ง|ส่งเมื่อ|วันที่|ถึง)\s*:/miu',
            // ลายเซ็น
            '/^--$/m',
            '/^(Sent from my |Get Outlook for |ส่งจาก|ดาวน์โหลด Outlook )[^\n]{0,60}(\n|\z)(?!.*\S)/msu'
        ];
        $cut = strlen($text);
        foreach ($marks as $mark) {
            if (preg_match($mark, $text, $match, PREG_OFFSET_CAPTURE) && $match[0][1] < $cut) {
                $cut = $match[0][1];
            }
        }
        $result = self::withoutQuoted(substr($text, 0, $cut));
        if ($result === '' && preg_match('/^>/m', $text)) {
            // พิมพ์ตอบไว้ใต้ข้อความเดิม
            foreach (array_slice($marks, 0, 6) as $mark) {
                $text = (string) preg_replace($mark, '', $text);
            }
            $result = self::withoutQuoted($text);
        }

        return $result;
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function withoutQuoted($text)
    {
        return trim((string) preg_replace('/\n{3,}/', "\n\n", (string) preg_replace('/^>[^\n]*(\n|\z)/m', '', $text)));
    }

    /**
     * อีเมลล่าสุดที่อ่านแล้ว สำหรับหน้าตั้งค่า
     *
     * @return array
     */
    public static function recent()
    {
        if (!self::ready()) {
            return [];
        }
        $labels = [
            'reply' => 'Added to the ticket',
            'new' => 'Opened a new ticket',
            'auto' => 'Skipped, sent automatically',
            'duplicate' => 'Skipped, already received',
            'gone' => 'Deleted or moved before it was read',
            'processing' => 'Not finished, will try again',
            'hold_sender' => 'Not accepted, the sender address is not valid',
            'hold_auth' => 'Not accepted, the sender address may be forged',
            'hold_other' => 'Not accepted, sent from an address that is not the customer of the ticket',
            'hold_new' => 'Not accepted, not a reply and this sender cannot open a ticket by email',
            'hold_staff' => 'Not accepted, staff must reply on the website',
            'hold_limit' => 'Not accepted, too many emails',
            'hold_size' => 'Not accepted, the email is too large',
            'hold_empty' => 'Not accepted, there is no message',
            'error' => 'Not accepted, an error occurred'
        ];
        $rows = \Kotchasan\Model::createQuery()
            ->select('M.sender', 'M.subject', 'M.result', 'M.created_at', 'M.helpdesk_id', 'R.ticket_no')
            ->from('helpdesk_mail M')
            ->join('helpdesk R', [['R.id', 'M.helpdesk_id']], 'LEFT')
            ->where([['M.result', '!=', 'start']])
            ->orderBy('M.id', 'DESC')
            ->limit(20)
            ->fetchAll();
        $result = [];
        foreach ($rows as $item) {
            $result[] = [
                'created_at' => $item->created_at,
                'sender' => (string) $item->sender,
                'subject' => (string) $item->subject,
                'result' => Language::get($labels[$item->result] ?? 'Not accepted, an error occurred'),
                'is_ok' => in_array($item->result, ['reply', 'new'], true) ? 1 : 0,
                'helpdesk_id' => empty($item->ticket_no) ? 0 : (int) $item->helpdesk_id,
                'ticket_no' => (string) $item->ticket_no
            ];
        }

        return $result;
    }
}
