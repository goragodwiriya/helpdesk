<?php
/**
 * @filesource modules/knowledge/models/search.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Search;

use Kotchasan\Database\Sql;

/**
 * ค้นหาบทความ (หน้าเว็บ แบบฟอร์มเปิด Ticket และแชตเรียกจากที่นี่ที่เดียว)
 *
 * ภาษาไทยไม่มีช่องว่างระหว่างคำ และ MariaDB ไม่มี ngram parser ของ FULLTEXT
 * จึงตัดคำถามเป็นชิ้นละสามตัวอักษร (คำอังกฤษและตัวเลขใช้ทั้งคำ) แล้วนับว่าบทความมีกี่ชิ้น
 * ชิ้นที่พบน้อยบทความมีน้ำหนักมากกว่า ใช้เพียง LIKE จึงได้ผลเหมือนกันทุกรุ่นของฐานข้อมูล
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * ความยาวคำถามที่ใช้ และจำนวนชิ้นสูงสุด
     */
    const MAX_QUERY = 200;
    const MAX_GRAMS = 40;

    /**
     * สัดส่วนน้ำหนักของชิ้นที่ต้องพบ จึงนับว่าเกี่ยวข้อง
     */
    const MIN_RELEVANCE = 0.4;

    /**
     * คำถามทั่วไปที่ไม่ช่วยแยกบทความ
     */
    const STOP = ['ทำอย่างไร', 'อย่างไร', 'ทำยังไง', 'ยังไง', 'ทำไงดี', 'ทำไง', 'ได้ไหม', 'ได้มั้ย', 'หรือไม่', 'หรือเปล่า', 'ไหม', 'มั้ย', 'ครับผม', 'ครับ', 'ค่ะ', 'หน่อย', 'อยากทราบ', 'สอบถาม', 'รบกวน'];
    const STOP_WORDS = ['how', 'to', 'the', 'an', 'is', 'are', 'do', 'does', 'did', 'can', 'my', 'me', 'it', 'in', 'on', 'of', 'for', 'and', 'or', 'what', 'why', 'when', 'please', 'you', 'we', 'with', 'not', 'cannot'];

    /**
     * ค้นหาบทความ เรียงจากเกี่ยวข้องมากที่สุด
     *
     * @param string $query
     * @param array $status สถานะที่ผู้ค้นหามีสิทธิ์อ่าน (Knowledge\Article\Model::visible)
     * @param int $limit
     * @param int $offset
     * @param string $category ค่าว่าง = ทุกหมวดหมู่
     *
     * @return array [รายการ, จำนวนที่พบทั้งหมด] แต่ละรายการมี id topic category updated_at score (0-1) และ excerpt
     */
    public static function find($query, array $status, $limit = 10, $offset = 0, $category = '')
    {
        $status = array_values(array_unique(array_map('intval', $status)));
        $phrase = self::normalize(mb_substr((string) $query, 0, self::MAX_QUERY));
        $grams = self::grams($phrase);
        if (empty($grams) || empty($status) || !\Knowledge\Article\Model::ready()) {
            return [[], 0];
        }
        $where = [['status', $status]];
        if ($category !== '') {
            $where[] = ['category', $category];
        }

        // อ่านเนื้อหาทั้งหมดรอบเดียว ฐานข้อมูลบอกว่าบทความใดมีชิ้นใดบ้างเป็นบิต แล้วให้คะแนนที่นี่
        $text = [];
        $topic = [];
        foreach ($grams as $i => $gram) {
            $text[] = self::like('search_text', $gram).'*'.(1 << $i);
            $topic[] = self::like('search_topic', $gram).'*'.(1 << $i);
        }
        $articles = \Kotchasan\Model::createQuery()
            ->select(
                'id',
                'views',
                Sql::create('('.implode('+', $text).') AS `in_text`'),
                Sql::create('('.implode('+', $topic).') AS `in_topic`'),
                Sql::create(self::like('search_text', $phrase).' AS `in_full`')
            )
            ->from('knowledge')
            ->where($where)
            ->fetchAll();
        $total = count($articles);
        $weights = [];
        foreach (array_keys($grams) as $i) {
            $found = 0;
            foreach ($articles as $article) {
                $found += ((int) $article->in_text >> $i) & 1;
            }
            $weights[$i] = log(1 + ($total + 1) / ($found + 1));
        }
        $sum = array_sum($weights);
        $scores = [];
        $views = [];
        foreach ($articles as $article) {
            $relevance = 0;
            $title = 0;
            foreach ($weights as $i => $weight) {
                $relevance += $weight * (((int) $article->in_text >> $i) & 1);
                $title += $weight * (((int) $article->in_topic >> $i) & 1);
            }
            if ($relevance / $sum >= self::MIN_RELEVANCE) {
                $scores[(int) $article->id] = round($relevance / $sum * 0.6 + $title / $sum * 0.3 + (int) $article->in_full * 0.1, 3);
                $views[(int) $article->id] = (int) $article->views;
            }
        }
        unset($articles);
        $count = count($scores);
        // คะแนนเท่ากัน บทความที่อ่านบ่อยและใหม่กว่ามาก่อน
        uksort($scores, function ($a, $b) use ($scores, $views) {
            return [$scores[$b], $views[$b], $b] <=> [$scores[$a], $views[$a], $a];
        });
        $ids = array_slice(array_keys($scores), max(0, (int) $offset), max(1, (int) $limit));
        if (empty($ids)) {
            return [[], $count];
        }
        $rows = \Kotchasan\Model::createQuery()
            ->select('id', 'topic', 'category', 'detail', 'updated_at')
            ->from('knowledge')
            ->where([['id', $ids]])
            ->fetchAll();
        usort($rows, function ($a, $b) use ($ids) {
            return array_search((int) $a->id, $ids, true) <=> array_search((int) $b->id, $ids, true);
        });
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => (int) $row->id,
                'topic' => (string) $row->topic,
                'category' => (string) $row->category,
                'updated_at' => $row->updated_at,
                'score' => $scores[(int) $row->id],
                'excerpt' => self::excerpt($row->detail, $grams)
            ];
        }

        return [$result, $count];
    }

    /**
     * ปรับข้อความให้เทียบกันได้ เหลือเพียงตัวอักษร ตัวเลข สระ และวรรณยุกต์
     *
     * @param string $text ข้อความธรรมดา ไม่ใช่ HTML
     *
     * @return string
     */
    public static function normalize($text)
    {
        $text = mb_strtolower(mb_convert_encoding((string) $text, 'UTF-8', 'UTF-8'), 'UTF-8');
        // แป้นพิมพ์และโปรแกรมต่างกันพิมพ์สระอำกับสระแอได้สองแบบ
        $text = str_replace(["\u{0e4d}\u{0e32}", "\u{0e40}\u{0e40}"], ["\u{0e33}", "\u{0e41}"], $text);
        $text = (string) preg_replace('/[\x{00ad}\x{200b}-\x{200f}\x{2060}\x{feff}]+/u', '', $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $text));
    }

    /**
     * ชิ้นของคำถามที่ใช้ค้นหา
     *
     * @param string $query
     *
     * @return array
     */
    public static function words($query)
    {
        return self::grams(self::normalize(mb_substr((string) $query, 0, self::MAX_QUERY)));
    }

    /**
     * ตัดคำถามที่ปรับรูปแล้วเป็นชิ้น
     *
     * @param string $phrase
     *
     * @return array
     */
    private static function grams($phrase)
    {
        $result = self::split((string) str_replace(self::STOP, ' ', $phrase), true);

        // ทั้งคำถามเป็นคำทั่วไป ใช้ตามที่พิมพ์
        return empty($result) ? self::split($phrase, false) : $result;
    }

    /**
     * @param string $text
     * @param bool $skip ข้ามคำอังกฤษทั่วไป
     *
     * @return array
     */
    private static function split($text, $skip)
    {
        $grams = [];
        preg_match_all('/[\x{0e00}-\x{0e7f}]+|[^\x{0e00}-\x{0e7f}\s]+/u', $text, $words);
        foreach ($words[0] as $word) {
            $length = mb_strlen($word);
            if ($length < 2 || ($skip && in_array($word, self::STOP_WORDS, true))) {
                continue;
            }
            // ภาษาที่ไม่เว้นวรรคระหว่างคำ
            if ($length > 3 && preg_match('/^[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Han}\p{Hiragana}\p{Katakana}\p{M}]+$/u', $word)) {
                for ($i = 0; $i <= $length - 3; $i++) {
                    $grams[mb_substr($word, $i, 3)] = true;
                }
            } else {
                $grams[$word] = true;
            }
        }

        return array_map('strval', array_slice(array_keys($grams), 0, self::MAX_GRAMS));
    }

    /**
     * เงื่อนไข LIKE ค่ามาจาก normalize() เท่านั้น จึงไม่มีเครื่องหมายใด ๆ รวมถึง % _ ' และ \
     *
     * @param string $column
     * @param string $text
     *
     * @return string
     */
    private static function like($column, $text)
    {
        return '(`'.$column."` LIKE '%".preg_replace('/[^\p{L}\p{N}\p{M} ]+/u', '', $text)."%')";
    }

    /**
     * ข้อความบางส่วนของบทความรอบจุดที่พบ
     *
     * @param string $html
     * @param array $grams
     *
     * @return string
     */
    public static function excerpt($html, array $grams = [])
    {
        $text = \Knowledge\Html\Model::text($html);
        $start = 0;
        $lower = mb_strtolower($text, 'UTF-8');
        foreach ($grams as $gram) {
            $at = mb_strpos($lower, $gram);
            if ($at !== false) {
                $start = max(0, $at - 40);
                break;
            }
        }
        // ไม่เริ่มที่สระหรือวรรณยุกต์ และไม่ตัดหลังสระหน้า (เ แ โ ใ ไ)
        while ($start > 0 && preg_match('/^(.[\p{M}\x{0e30}-\x{0e3a}\x{0e45}-\x{0e4e}]|[\x{0e40}-\x{0e44}])/us', mb_substr($text, $start - 1, 2))) {
            $start--;
        }
        $result = mb_substr($text, $start, 180);

        return ($start > 0 ? '…' : '').$result.(mb_strlen($text) > $start + 180 ? '…' : '');
    }
}
