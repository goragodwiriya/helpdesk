<?php
/**
 * @filesource modules/chat/models/notify.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Notify;

use Kotchasan\Language;

/**
 * แจ้งเจ้าหน้าที่ว่ามีลูกค้ารออยู่ในแชต
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * คำขอใน 10 นาทีเกินจำนวนนี้ไม่ส่งแจ้งเตือนอีก ยังเห็นได้ในหน้าแชต
     */
    const MAX_REQUESTS = 20;

    /**
     * @param object $room
     * @param string $question
     */
    public static function send($room, $question)
    {
        if (self::$cfg->demo_mode || \Chat\Room\Model::recentRequests() > self::MAX_REQUESTS) {
            return;
        }
        $emails = [];
        $lines = [];
        $telegrams = [];
        if (!empty(self::$cfg->telegram_chat_id)) {
            $telegrams[self::$cfg->telegram_chat_id] = self::$cfg->telegram_chat_id;
        }
        $agents = \Kotchasan\Model::createQuery()
            ->select('username', 'name', 'line_uid', 'telegram_id')
            ->from('user')
            ->where([['active', 1]])
            ->where([
                ['status', 1],
                ['permission', 'LIKE', '%,can_manage_helpdesk,%'],
                ['permission', 'LIKE', '%,helpdesk_agent,%']
            ], 'OR')
            ->fetchAll();
        foreach ($agents as $agent) {
            if (\Kotchasan\Validator::email($agent->username)) {
                $emails[] = $agent->name.'<'.$agent->username.'>';
            }
            if (!empty($agent->line_uid)) {
                $lines[] = $agent->line_uid;
            }
            if (!empty($agent->telegram_id)) {
                $telegrams[$agent->telegram_id] = $agent->telegram_id;
            }
        }

        $title = Language::get('A customer is waiting in the chat');
        $customer = \Chat\Desk\Model::customer($room);
        $url = \Gcms\Api::siteUrl().'chat-desk?id='.$room->id;
        $plain = $title."\n".Language::get('Customer').' : '.$customer['name']."\n".$question."\nURL : ".$url;
        // แจ้งไม่สำเร็จต้องไม่ทำให้ลูกค้าส่งเรื่องไม่ได้
        try {
            if (!empty(self::$cfg->telegram_bot_token) && !empty($telegrams)) {
                \Gcms\Telegram::sendTo($telegrams, $plain);
            }
            if (!empty(self::$cfg->line_channel_access_token) && !empty($lines)) {
                \Gcms\Line::sendTo($lines, $plain);
            }
            if (self::$cfg->noreply_email != '') {
                $escape = function ($text) {
                    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
                };
                $body = '<p><b>'.$escape($title).'</b></p><p>'.$escape(Language::get('Customer').' : '.$customer['name']).'</p><p>'.nl2br($escape($question)).'</p>'
                    .'<p><a href="'.$escape($url).'">'.$escape(Language::get('Open the chat')).'</a></p>';
                foreach ($emails as $email) {
                    \Kotchasan\Email::send($email, self::$cfg->noreply_email, '['.\Kotchasan\Text::plainText(self::$cfg->web_title).'] '.$title, $body);
                }
            }
        } catch (\Exception $e) {
            \Kotchasan\Logger::error('Chat notification: '.$e->getMessage());
        }
    }
}
