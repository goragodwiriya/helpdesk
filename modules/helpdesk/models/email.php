<?php
/**
 * @filesource modules/helpdesk/models/email.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Email;

use Kotchasan\Database\Sql;
use Kotchasan\Date;
use Kotchasan\Language;
use Kotchasan\Validator;

/**
 * แจ้งเตือนความเคลื่อนไหวของ Ticket ทางอีเมล LINE และ Telegram
 *
 * ผู้รับเหมือนระบบเดิมทุกประการ
 * - เปิด Ticket ใหม่ : ผู้แจ้ง, แอดมิน, หัวหน้า Agent และ Agent ทุกคน
 * - ตอบ Ticket      : ผู้แจ้ง, เจ้าของงาน, Agent ที่เคยตอบ, แอดมิน และหัวหน้า Agent
 *                     (ยังไม่มีผู้รับผิดชอบ ส่งให้ Agent ทุกคน)
 * ข้อความที่ทำเครื่องหมาย Private จะไม่ถูกส่งให้ผู้แจ้ง
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * ขนาดรวมของไฟล์ที่แนบไปกับอีเมล (ไบต์)
     */
    const MAX_ATTACHMENT = 10485760;

    /**
     * ส่งข้อความแจ้งเตือน คืนค่าข้อความผลลัพธ์สำหรับแสดงให้ผู้ใช้
     *
     * @param int $id ID ของ Ticket
     * @param int $status_id ID ของข้อความที่เพิ่งบันทึก
     * @param int $private 1 = ข้อความภายใน ไม่ส่งให้ผู้แจ้ง
     * @param bool $isNew true = เพิ่งเปิด Ticket, false = ตอบกลับ (ดูจากสถานะไม่ได้ ตอบแล้วสถานะอาจยังเป็นสถานะแรก)
     * @param bool $byEmail true = ผู้แจ้งส่งมาทางอีเมล ไม่ส่งข้อความเดิมกลับไปอีก
     *
     * @return string
     */
    public static function send($id, $status_id, $private = 0, $isNew = false, $byEmail = false)
    {
        $guestColumns = \Helpdesk\Inbound\Model::ready();
        $order = \Kotchasan\Model::createQuery()
            ->select(
                'R.id',
                'R.ticket_no',
                'R.subject',
                'R.detail',
                'R.category',
                'R.priority',
                'R.status',
                'R.created_at',
                'R.customer_id',
                'R.agent_id owner_id',
                'S.comment',
                'S.agent_id author_id',
                $guestColumns ? 'R.guest_name' : "'' guest_name",
                $guestColumns ? 'R.guest_email' : "'' guest_email",
                Sql::GROUP_CONCAT('A.agent_id', 'agents', ',', true)
            )
            ->from('helpdesk R')
            ->join('helpdesk_status A', [['A.helpdesk_id', 'R.id'], ['A.agent_id', '>', 0]], 'LEFT')
            ->join('helpdesk_status S', [['S.helpdesk_id', 'R.id'], ['S.id', (int) $status_id]], 'LEFT')
            ->where([['R.id', (int) $id]])
            ->groupBy('R.id')
            ->first();

        if (!$order) {
            return Language::get('No data available');
        }

        $statuses = \Helpdesk\Category\Model::map('ticketstatus', false);
        $priorities = \Helpdesk\Category\Model::map('ticketpriority', false);
        $categories = \Helpdesk\Category\Model::map('category', false);

        // รายชื่อผู้รับ
        if (self::$cfg->demo_mode) {
            // โหมดตัวอย่าง ส่งหาแอดมินและผู้แจ้งเท่านั้น
            $where = [['id', [1, (int) $order->customer_id]]];
        } elseif ($isNew) {
            $where = [
                ['id', (int) $order->customer_id],
                ['status', 1],
                ['permission', 'LIKE', '%,can_manage_helpdesk,%'],
                ['permission', 'LIKE', '%,helpdesk_agent,%']
            ];
        } else {
            $agents = array_filter(array_map('intval', explode(',', (string) $order->agents)));
            if (!empty($order->owner_id)) {
                $agents[] = (int) $order->owner_id;
            }
            $unassigned = empty($agents);
            $agents[] = (int) $order->customer_id;
            $where = [
                ['id', array_values(array_unique($agents))],
                ['status', 1],
                ['permission', 'LIKE', '%,can_manage_helpdesk,%']
            ];
            if ($unassigned) {
                $where[] = ['permission', 'LIKE', '%,helpdesk_agent,%'];
            }
        }

        $customer = '';
        $mailto = '';
        $line_uid = '';
        $telegram_id = '';
        $isGuest = (int) $order->customer_id === 0 && (string) $order->guest_email !== '';
        if ($isGuest) {
            $customer = $order->guest_name;
            $mailto = empty($private) ? $order->guest_email : '';
        }
        // ตอบทางอีเมลแล้วไม่ต้องได้สำเนาของตัวเอง
        $toCustomer = empty($private) && !($byEmail && !$isNew);
        $emails = [];
        $lines = [];
        $telegrams = [];
        if (!empty(self::$cfg->telegram_chat_id)) {
            $telegrams[self::$cfg->telegram_chat_id] = self::$cfg->telegram_chat_id;
        }

        $recipients = \Kotchasan\Model::createQuery()
            ->select('id', 'username', 'name', 'line_uid', 'telegram_id')
            ->from('user')
            ->where([['active', 1]])
            ->where($where, 'OR')
            ->fetchAll();

        foreach ($recipients as $item) {
            if ((int) $item->id === (int) $order->customer_id) {
                $customer = $item->name;
                if ($toCustomer) {
                    $mailto = $item->username;
                    $line_uid = $item->line_uid;
                    $telegram_id = $item->telegram_id;
                }
            } else {
                $emails[] = $item->name.'<'.$item->username.'>';
                if (!empty($item->line_uid)) {
                    $lines[] = $item->line_uid;
                }
                if (!empty($item->telegram_id)) {
                    $telegrams[$item->telegram_id] = $item->telegram_id;
                }
            }
        }

        if (!$toCustomer) {
            $mailto = '';
        }

        // ข้อความเก็บแบบ textarea() (เช่น $ เป็น &#36;) แปลงกลับก่อนส่ง
        $message = \Kotchasan\Text::untextarea($isNew ? $order->detail : $order->comment);
        $status_text = \Helpdesk\Category\Model::topicOf($statuses, $order->status);
        $status_color = \Helpdesk\Category\Model::colorOf($statuses, $order->status);
        $url = \Gcms\Api::siteUrl().'helpdesk-detail?id='.$order->id;

        // ข้อความสั้นสำหรับ LINE และ Telegram (ของเดิมเป็น plain text)
        $plain = Language::trans(implode("\n", [
            '{LNG_Helpdesk} : '.$order->ticket_no,
            '{LNG_Customer} : '.$customer,
            '{LNG_Created} : '.Date::format($order->created_at),
            '{LNG_Subject} : '.$order->subject,
            '{LNG_Status} : '.$status_text,
            '{LNG_Detail} : '.$message
        ]));
        $admin_plain = $plain."\nURL : ".$url;
        $user_plain = $admin_plain.'&openExternalBrowser=1';

        $ret = [];

        // Telegram
        if (!empty(self::$cfg->telegram_bot_token)) {
            if (!empty($telegrams)) {
                $err = \Gcms\Telegram::sendTo($telegrams, $admin_plain);
                if ($err != '') {
                    $ret[] = $err;
                }
            }
            if (!empty($telegram_id)) {
                $err = \Gcms\Telegram::sendTo($telegram_id, $user_plain);
                if ($err != '') {
                    $ret[] = $err;
                }
            }
        }

        // LINE
        if (!empty(self::$cfg->line_channel_access_token)) {
            if (!empty($lines)) {
                $err = \Gcms\Line::sendTo($lines, $admin_plain);
                if ($err != '') {
                    $ret[] = $err;
                }
            }
            if (!empty($line_uid)) {
                $err = \Gcms\Line::sendTo($line_uid, $user_plain);
                if ($err != '') {
                    $ret[] = $err;
                }
            }
        }

        // อีเมล
        if (self::$cfg->noreply_email != '') {
            $subject = '['.\Kotchasan\Text::plainText(self::$cfg->web_title).'] '.Language::get('Helpdesk').' '.$order->ticket_no.' : '.$status_text;
            $variables = [
                'WEB_TITLE' => self::$cfg->web_title,
                'WEB_URL' => \Gcms\Api::siteUrl(),
                'HEADLINE' => Language::get($isNew ? 'New ticket' : 'Ticket updated'),
                'TICKET_NO' => $order->ticket_no,
                'CUSTOMER' => htmlspecialchars((string) $customer, ENT_QUOTES, 'UTF-8', false),
                'SUBJECT' => htmlspecialchars((string) $order->subject, ENT_QUOTES, 'UTF-8', false),
                'CATEGORY' => \Helpdesk\Category\Model::topicOf($categories, $order->category),
                'PRIORITY' => \Helpdesk\Category\Model::topicOf($priorities, $order->priority),
                'CREATED_AT' => Date::format($order->created_at),
                'STATUS' => $status_text,
                'STATUS_COLOR' => $status_color,
                'MESSAGE' => nl2br(htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8')),
                'VIEW' => self::viewButton($url),
                'ACTIONS' => '',
                'MARKER' => '',
                'FOOTER' => '{LNG_This email was sent automatically, please do not reply.}'
            ];

            if (Validator::email($mailto)) {
                $variables['INTRO'] = self::intro('helpdesk_mail_user', 'Your ticket has been updated.');
                $body = $variables;
                // ปุ่มตอบว่าแก้ได้แล้วหรือยัง มีเฉพาะในอีเมลของผู้แจ้งที่แจ้งคำตอบของเจ้าหน้าที่
                if (!$isNew && (int) $order->author_id > 0 && (int) $order->author_id !== (int) $order->customer_id) {
                    $body['ACTIONS'] = \Helpdesk\Answer\Model::buttons($order->id, $status_id, $order->customer_id, $order->status);
                }
                $files = [];
                if ($isGuest) {
                    // เข้าระบบไม่ได้ ไม่มีหน้า Ticket ให้เปิด ไฟล์ของเจ้าหน้าที่จึงแนบไปกับอีเมล
                    $body['VIEW'] = '';
                    $files = $isNew ? [] : \Helpdesk\Attachment\Model::paths($status_id);
                }
                if ($isNew && $byEmail) {
                    // ที่อยู่ผู้ส่งปลอมได้ ไม่ส่งข้อความ หัวเรื่อง หรือชื่อที่ได้รับมาต่อไปยังที่อยู่นั้น
                    $body['MESSAGE'] = Language::get('We have received your message. Our staff will reply to you.');
                    if ($isGuest) {
                        $body['SUBJECT'] = '-';
                        $body['CUSTOMER'] = htmlspecialchars($mailto, ENT_QUOTES, 'UTF-8');
                    }
                }
                $error = self::mailCustomer($order, $isGuest ? '' : $customer, $mailto, $subject, $body, $files);
                if ($error !== '') {
                    $ret[] = $error;
                }
            }

            if (!empty($emails)) {
                $variables['INTRO'] = self::intro('helpdesk_mail_agent', 'A ticket needs your attention.');
                $body = self::render($variables);
                foreach ($emails as $item) {
                    $err = \Kotchasan\Email::send($item, self::$cfg->noreply_email, $subject, $body);
                    if ($err->error()) {
                        $ret[] = strip_tags($err->getErrorMessage());
                    }
                }
            }
        }

        return empty($ret)
            ? Language::get('Your message was sent successfully')
            : implode("\n", array_unique($ret));
    }

    /**
     * ส่งอีเมลถึงผู้แจ้ง ถ้าเปิดรับอีเมลไว้ผู้แจ้งตอบกลับมาที่กล่องเมลได้
     *
     * @param object $order
     * @param string $name
     * @param string $mailto
     * @param string $subject
     * @param array $variables
     * @param array $files path ของไฟล์แนบ
     *
     * @return string ข้อผิดพลาด
     */
    private static function mailCustomer($order, $name, $mailto, $subject, array $variables, array $files)
    {
        $canReply = \Helpdesk\Inbound\Model::enabled();
        if (!$canReply && empty($files)) {
            $err = \Kotchasan\Email::send($name === '' ? $mailto : $name.'<'.$mailto.'>', self::$cfg->noreply_email, $subject, self::render($variables));

            return $err->error() ? strip_tags($err->getErrorMessage()) : '';
        }

        $reference = '';
        if ($canReply) {
            $reference = \Helpdesk\Inbound\Model::reference($order->id, $order->customer_id, $order->guest_email);
            $variables['MARKER'] = '##- {LNG_Please type your reply above this line} -##';
            $variables['FOOTER'] = '{LNG_You can reply to this email to add a message to the ticket.} [ref:'.$reference.']';
        }
        $html = self::render($variables);
        $charset = empty(self::$cfg->email_charset) ? 'utf-8' : strtolower(self::$cfg->email_charset);
        $encode = function ($text) use ($charset) {
            return $charset === 'utf-8' ? $text : (string) iconv('utf-8', $charset.'//TRANSLIT', $text);
        };

        $mail = \Kotchasan\Email::mailer($charset);
        $title = $encode(\Kotchasan\Text::plainText(self::$cfg->web_title));
        $mail->setFrom(self::$cfg->noreply_email, $title);
        $mail->addReplyTo($canReply ? self::$cfg->helpdesk_inbox_address : self::$cfg->noreply_email, $title);
        $mail->addAddress($mailto, $encode(trim(strip_tags($name))));
        $mail->Subject = $encode($subject);
        $mail->msgHTML($encode($html));
        $text = preg_replace(['#</(p|div|tr|td|table)>#i', '/[ \t]+/', '/\s*\n\s*/'], ["\n", ' ', "\n"], $html);
        $mail->AltBody = $encode(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        // โปรแกรมตอบอัตโนมัติไม่ตอบอีเมลที่มีหัวนี้
        $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
        $mail->addCustomHeader('X-Auto-Response-Suppress', 'All');
        if ($reference !== '') {
            $domain = substr((string) strrchr(self::$cfg->helpdesk_inbox_address, '@'), 1);
            $mail->MessageID = '<'.$reference.'.'.bin2hex(random_bytes(8)).'@'.$domain.'>';
        }
        $size = 0;
        $skipped = false;
        foreach ($files as $file) {
            $size += (int) filesize($file);
            if ($size > self::MAX_ATTACHMENT) {
                $skipped = true;
                break;
            }
            $mail->addAttachment($file);
        }
        if (!$mail->send()) {
            return strip_tags($mail->ErrorInfo);
        }

        return $skipped ? Language::get('Some files are too large to send by email') : '';
    }

    /**
     * ปุ่มเปิดหน้า Ticket ในอีเมล
     *
     * @param string $url
     *
     * @return string
     */
    private static function viewButton($url)
    {
        return '<p style="margin:24px 0 0"><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" style="display:inline-block;padding:11px 22px;background:#2563eb;color:#ffffff;'
            .'text-decoration:none;border-radius:6px;font-size:14px;font-weight:600">{LNG_View} {LNG_Ticket}</a></p>';
    }

    /**
     * ข้อความเกริ่นนำของอีเมล แก้ไขได้จากหน้าตั้งค่าของโมดูล
     *
     * @param string $key คีย์ใน config
     * @param string $default ข้อความปริยาย
     *
     * @return string
     */
    protected static function intro($key, $default)
    {
        $text = isset(self::$cfg->{$key}) ? trim((string) self::$cfg->{$key}) : '';

        return $text === '' ? Language::get($default) : $text;
    }

    /**
     * แทนค่าตัวแปรลงในเทมเพลตอีเมลของโมดูล
     *
     * @param array $variables
     *
     * @return string
     */
    protected static function render(array $variables)
    {
        $file = ROOT_PATH.'modules/helpdesk/views/email.html';
        $template = is_file($file) ? file_get_contents($file) : '%MESSAGE%';
        // แปลเทมเพลตก่อน แล้วแทนค่ารอบเดียว ข้อความของผู้ใช้จึงไม่ถูกแทนค่าซ้ำ
        foreach (['ACTIONS', 'VIEW', 'MARKER', 'FOOTER'] as $key) {
            $variables[$key] = Language::trans((string) ($variables[$key] ?? ''));
        }
        $replace = [];
        foreach ($variables as $key => $value) {
            $replace['%'.$key.'%'] = (string) $value;
        }

        return strtr(Language::trans($template), $replace);
    }
}
