<?php
/**
 * @filesource modules/helpdesk/models/answer.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Answer;

use Kotchasan\Database\Sql;
use Kotchasan\Language;

/**
 * ปุ่ม "แก้ได้แล้ว" และ "ยังไม่หาย" ในอีเมลของผู้แจ้ง
 *
 * ลิงก์ลงลายเซ็นไว้กับ Ticket คำตอบ ผู้แจ้ง และการกระทำ เปิดลิงก์อย่างเดียวไม่เปลี่ยนอะไร
 * (โปรแกรมสแกนอีเมลเปิดลิงก์เองได้) ต้องกดยืนยันในหน้าเว็บอีกครั้ง
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * อายุของลิงก์ (วินาที) 14 วัน
     */
    const TTL = 1209600;

    /**
     * จำนวนข้อความของผู้แจ้งหลังคำตอบเดียวกัน ก่อนที่ลิงก์จะหยุดรับ
     */
    const MAX_ANSWERS = 5;

    const SOLVED = 'solved';
    const UNSOLVED = 'unsolved';

    /**
     * ลิงก์ของปุ่ม คืนค่าว่างถ้าระบบยังไม่มี password_key
     *
     * @param string $action
     * @param int $helpdesk_id
     * @param int $status_id คำตอบของเจ้าหน้าที่ที่ส่งไปในอีเมล
     * @param int $customer_id
     * @param int|null $expire
     *
     * @return string
     */
    public static function url($action, $helpdesk_id, $status_id, $customer_id, $expire = null)
    {
        $data = implode('.', [$action, (int) $helpdesk_id, (int) $status_id, (int) $customer_id, $expire === null ? time() + self::TTL : (int) $expire]);
        $sign = self::sign($data);

        return $sign === '' ? '' : \Gcms\Api::siteUrl().'helpdesk-answer?t='.$data.'.'.$sign;
    }

    /**
     * ลายเซ็นของลิงก์
     *
     * @param string $data
     *
     * @return string
     */
    private static function sign($data)
    {
        $key = (string) (self::$cfg->password_key ?? '');

        return $key === '' ? '' : hash_hmac('sha256', $data, hash_hmac('sha256', 'helpdesk answer link', $key, true));
    }

    /**
     * ปุ่มที่ใช้ได้กับสถานะของ Ticket
     *
     * @param int $status
     *
     * @return array
     */
    public static function actions($status)
    {
        return (int) $status === (int) self::$cfg->helpdesk_closed_status ? [self::UNSOLVED] : [self::SOLVED, self::UNSOLVED];
    }

    /**
     * ตรวจลิงก์กับสถานะล่าสุดของ Ticket
     *
     * @param string $token
     *
     * @return array [action, ticket|null, ข้อความเมื่อใช้ไม่ได้, บันทึกไปแล้วหรือยัง]
     */
    public static function check($token)
    {
        $invalid = 'This link is invalid or has expired';
        if (!is_string($token) || !preg_match('/^((solved|unsolved)\.(\d{1,10})\.(\d{1,10})\.(\d{1,10})\.(\d{1,11}))\.([0-9a-f]{64})$/', $token, $match)) {
            return ['', null, $invalid, false];
        }
        $sign = self::sign($match[1]);
        if ($sign === '' || !hash_equals($sign, $match[7]) || (int) $match[6] < time()) {
            return ['', null, $invalid, false];
        }
        $action = $match[2];
        $status_id = (int) $match[4];
        $customer_id = (int) $match[5];

        $ticket = \Kotchasan\Model::createQuery()
            ->select('R.id', 'R.ticket_no', 'R.subject', 'R.status', 'R.customer_id', 'U.active', \Helpdesk\Inbound\Model::ready() ? 'R.guest_email' : "'' guest_email")
            ->from('helpdesk R')
            ->join('user U', [['U.id', 'R.customer_id']], 'LEFT')
            ->where([['R.id', (int) $match[3]], ['R.customer_id', $customer_id]])
            ->first();
        // ผู้แจ้งเป็นสมาชิกที่ยังใช้งานได้ หรือเปิด Ticket ทางอีเมลโดยไม่เป็นสมาชิก
        if (!$ticket || ($customer_id > 0 ? empty($ticket->active) : (string) $ticket->guest_email === '')) {
            return ['', null, $invalid, false];
        }

        // ใช้ได้กับคำตอบล่าสุดของเจ้าหน้าที่เท่านั้น
        $latest = \Kotchasan\Model::createQuery()
            ->select(Sql::MAX('id', 'id'))
            ->from('helpdesk_status')
            ->where([['helpdesk_id', (int) $ticket->id], ['agent_id', '>', 0], ['private', 0]])
            ->first();
        if (!$latest || (int) $latest->id !== $status_id) {
            return [$action, $ticket, 'There is a newer reply to this ticket, please use the latest email', false];
        }
        $answers = \Kotchasan\Model::createQuery()
            ->select(Sql::COUNT('id', 'count'))
            ->from('helpdesk_status')
            ->where([['helpdesk_id', (int) $ticket->id], ['member_id', $customer_id], ['agent_id', 0], ['private', 0], ['id', '>', $status_id]])
            ->first();
        $answers = $answers ? (int) $answers->count : 0;

        $status = (int) $ticket->status;
        if ($action === self::SOLVED && $status === (int) self::$cfg->helpdesk_closed_status) {
            return [$action, $ticket, 'This ticket is closed', $answers > 0];
        }
        if ($action === self::UNSOLVED && $answers > 0 && $status === (int) self::$cfg->helpdesk_reopened_status) {
            return [$action, $ticket, 'We have already received your answer', true];
        }
        if ($answers >= self::MAX_ANSWERS) {
            return [$action, $ticket, 'Please log in to reply to this ticket', false];
        }

        return [$action, $ticket, '', false];
    }

    /**
     * บันทึกคำตอบของผู้แจ้งเป็นข้อความใน Ticket แล้วเปลี่ยนสถานะ
     *
     * @param string $action
     * @param object $ticket
     * @param string $comment
     *
     * @return string ผลการแจ้งเตือน
     */
    public static function save($action, $ticket, $comment)
    {
        $now = date('Y-m-d H:i:s');
        $db = \Kotchasan\DB::create();
        $solved = $action === self::SOLVED;
        $text = Language::get($solved ? 'Solved (answered from the email)' : 'Not solved yet (answered from the email)');
        $status_id = $db->insert('helpdesk_status', [
            'helpdesk_id' => (int) $ticket->id,
            'comment' => $comment === '' ? $text : $text."\n".$comment,
            'agent_id' => 0,
            'member_id' => (int) $ticket->customer_id,
            'created_at' => $now,
            'private' => 0
        ]);
        $db->update('helpdesk', ['id', (int) $ticket->id], [
            'status' => (int) ($solved ? self::$cfg->helpdesk_closed_status : self::$cfg->helpdesk_reopened_status),
            'updated_at' => $now
        ]);
        \Index\Log\Model::add($ticket->id, 'helpdesk', 'Reply', ($solved ? 'Solved from email : ' : 'Not solved from email : ').$ticket->ticket_no, (int) $ticket->customer_id);

        return \Helpdesk\Email\Model::send($ticket->id, $status_id, 0);
    }

    /**
     * ปุ่มในอีเมล (HTML)
     *
     * @param int $helpdesk_id
     * @param int $status_id
     * @param int $customer_id
     * @param int $status
     *
     * @return string
     */
    public static function buttons($helpdesk_id, $status_id, $customer_id, $status)
    {
        $labels = [
            self::SOLVED => ['Solved', '#15803d'],
            self::UNSOLVED => ['Not solved yet', '#b45309']
        ];
        $cells = '';
        foreach (self::actions($status) as $action) {
            $url = self::url($action, $helpdesk_id, $status_id, $customer_id);
            if ($url === '') {
                return '';
            }
            list($label, $color) = $labels[$action];
            $cells .= '<td style="padding:0 10px 10px 0"><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" style="display:inline-block;padding:11px 22px;'
                .'background:'.$color.';color:#ffffff;text-decoration:none;border-radius:6px;font-size:14px;font-weight:600">{LNG_'.$label.'}</a></td>';
        }

        return '<p style="margin:22px 0 10px;font-size:15px;line-height:1.6">{LNG_Has your problem been solved?}</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0"><tr>'.$cells.'</tr></table>'
            .'<p style="margin:0;font-size:12px;line-height:1.6;color:#6b7280">{LNG_You will be asked to confirm on the page that opens. The buttons work for 14 days.}</p>';
    }
}
