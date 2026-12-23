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
     *
     * @return array [ข้อความ, data]
     */
    public static function answer($question, $login)
    {
        if (preg_match('/เจ้าหน้าที่|แอดมิน|พนักงาน|คุยกับคน|\b(human|agent|staff|real person)\b/iu', $question)) {
            return [Language::get('Would you like to talk to our staff?'), ['handoff' => 1]];
        }
        if (preg_match('/^\s*(สวัสดี|หวัดดี|ดีครับ|ดีค่ะ|hello|hi|hey)[\s\p{Thai}!.]{0,12}$/iu', $question)) {
            return [Language::get('Hello, please type your question.'), []];
        }
        $articles = [];
        list($items) = \Knowledge\Search\Model::find($question, \Knowledge\Article\Model::visible($login), self::ARTICLES);
        foreach ($items as $item) {
            $articles[] = ['id' => $item['id'], 'topic' => $item['topic'], 'excerpt' => $item['excerpt']];
        }
        if (empty($articles)) {
            return [Language::get('No article answers this question. Try other words, or ask our staff.'), ['handoff' => 1]];
        }

        return [Language::get('These articles may help'), ['articles' => $articles, 'handoff' => 1]];
    }
}
