<?php
/**
 * @filesource modules/chat/models/bot.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Bot;

use Kotchasan\Language;
use Kotchasan\Text;

/**
 * คำตอบอัตโนมัติจากคลังความรู้
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * จำนวนบทความต่อหนึ่งคำตอบ
     */
    const ARTICLES = 3;

    /**
     * ข้อความทักทายเมื่อเปิดแชต
     *
     * @return string
     */
    public static function greeting()
    {
        $text = trim(Text::untextarea((string) (self::$cfg->chat_greeting ?? '')));

        return $text === '' ? Language::get('Hello, how can we help you? Type your question and we will look it up in the knowledge base. You can ask for our staff at any time.') : $text;
    }

    /**
     * ตอบคำถามจากบทความที่ผู้ถามมีสิทธิ์อ่าน
     *
     * @param string $question
     * @param object|null $login
     * @param string $visitor ค่าแทนตัวผู้ถาม สำหรับจำกัดจำนวนครั้งที่ใช้ AI
     *
     * @return array [ข้อความ, data] data.ai = 1 เมื่อ AI เป็นผู้เขียน
     */
    public static function answer($question, $login, $visitor = '')
    {
        if (preg_match('/เจ้าหน้าที่|แอดมิน|พนักงาน|คุยกับคน|\b(human|agent|staff|real person)\b/iu', $question)) {
            return [Language::get('Would you like to talk to our staff?'), ['handoff' => 1]];
        }
        if (preg_match('/^\s*(สวัสดี|หวัดดี|ดีครับ|ดีค่ะ|hello|hi|hey)[\s\p{Thai}!.]{0,12}$/iu', $question)) {
            return [Language::get('Hello, please type your question.'), []];
        }
        $articles = [];
        $status = \Knowledge\Article\Model::visible($login);
        list($items) = \Knowledge\Search\Model::find($question, $status, self::ARTICLES);
        foreach ($items as $item) {
            $articles[$item['id']] = ['id' => $item['id'], 'topic' => $item['topic'], 'excerpt' => $item['excerpt']];
        }
        if (empty($articles)) {
            return [Language::get('No article answers this question. Try other words, or ask our staff.'), ['handoff' => 1]];
        }
        $answer = \Chat\Ai\Model::answer($question, array_keys($articles), $status, $visitor);
        if ($answer !== null) {
            list($text, $used) = $answer;
            if ($text !== '') {
                $used = array_values(array_intersect_key($articles, array_flip($used)));

                return [$text, ['articles' => $used, 'handoff' => 1, 'ai' => 1]];
            }

            return [Language::get('I could not find a clear answer. These articles may be related, or you can ask our staff.'), ['articles' => array_values($articles), 'handoff' => 1]];
        }

        return [Language::get('These articles may help'), ['articles' => array_values($articles), 'handoff' => 1]];
    }
}
