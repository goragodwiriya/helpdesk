<?php
/**
 * @filesource modules/knowledge/models/import.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Import;

use Knowledge\Article\Model as Article;
use Knowledge\Html\Model as Html;
use Kotchasan\Language;

/**
 * นำเข้าบทความทั้งชุดจากไฟล์ zip (รูปแบบของไฟล์อยู่ใน modules/knowledge/README.md)
 *
 * นำเข้าซ้ำได้ บทความที่เคยนำเข้าจะถูกปรับปรุง ไม่เพิ่มใหม่ บทความที่แก้ในเว็บนี้แล้วไม่ถูกเขียนทับ
 * จนกว่าจะสั่ง และไฟล์ใน zip ถูกอ่านตามชื่อที่บทความอ้างถึงเท่านั้น ไม่มีการแตกไฟล์ลงดิสก์
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * ค่า format ใน manifest.json และรุ่นที่อ่านได้
     */
    const FORMAT = 'helpdesk-knowledge';
    const VERSION = 1;

    /**
     * จำนวนบทความ และขนาดของไฟล์ (ไบต์) หลังคลายแล้ว
     */
    const MAX_ARTICLES = 1000;
    const MAX_TEXT = 1048576;
    const MAX_MEDIA = 52428800;

    /**
     * ฐานข้อมูลมีคอลัมน์ที่ใช้แล้วหรือยัง (อัปเดตไฟล์แล้วแต่ยังไม่ได้ปรับรุ่น)
     *
     * @return bool
     */
    public static function ready()
    {
        return (int) (self::$cfg->knowledge_ready ?? 0) >= 2;
    }

    /**
     * นำเข้า
     *
     * @param string $file ที่อยู่ของไฟล์ zip
     * @param int $status สถานะของบทความที่เพิ่มใหม่ บทความเดิมใช้สถานะที่ตั้งไว้ในเว็บ
     * @param int $member_id ผู้เขียนของบทความที่เพิ่มใหม่
     * @param bool $overwrite เขียนทับบทความที่แก้ในเว็บนี้ด้วย
     *
     * @throws \InvalidArgumentException ข้อความสำหรับแสดงต่อผู้ใช้
     *
     * @return array added updated same kept (จำนวนบทความ) missing (ชื่อไฟล์ที่บทความอ้างถึงแต่ใช้ไม่ได้)
     */
    public static function run($file, $status, $member_id, $overwrite = false)
    {
        if (!class_exists('ZipArchive')) {
            throw new \InvalidArgumentException(Language::get('This server cannot open zip files, turn on the PHP zip extension'));
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new \InvalidArgumentException(Language::get('The file is not a package of articles'));
        }
        try {
            return self::import($zip, self::manifest($zip), (int) $status, (int) $member_id, (bool) $overwrite);
        } finally {
            $zip->close();
        }
    }

    /**
     * @param \ZipArchive $zip
     * @param array $articles
     * @param int $status
     * @param int $member_id
     * @param bool $overwrite
     *
     * @return array
     */
    private static function import(\ZipArchive $zip, array $articles, $status, $member_id, $overwrite)
    {
        $result = ['added' => 0, 'updated' => 0, 'same' => 0, 'kept' => 0, 'missing' => []];
        $rows = self::existing(array_keys($articles));
        $categories = self::categories($articles);

        // รอบแรกจอง ID ให้บทความใหม่ก่อน ลิงก์ระหว่างบทความจึงชี้ได้ครบ
        // รายการบทความเรียงเรื่องที่ ID มากก่อน จึงเพิ่มจากท้ายไปต้นเพื่อให้ลำดับในหน้าเว็บตรงกับในไฟล์
        foreach (array_reverse($articles, true) as $key => $article) {
            if (!isset($rows[$key])) {
                $id = Article::store(0, [
                    'topic' => $article['topic'],
                    'keywords' => $article['keywords'],
                    'category' => $categories[$article['category']],
                    'detail' => '',
                    'status' => Article::DRAFT,
                    'member_id' => $member_id,
                    'helpdesk_id' => 0,
                    'import_key' => $key,
                    'import_hash' => ''
                ]);
                $rows[$key] = (object) ['id' => $id, 'topic' => '', 'keywords' => '', 'detail' => '', 'import_hash' => ''];
            }
        }
        $ids = [];
        foreach ($rows as $key => $row) {
            $ids[$key] = (int) $row->id;
        }

        $media = [];
        foreach ($articles as $key => $article) {
            $row = $rows[$key];
            list($source, $saved) = explode('.', $row->import_hash.'.');
            // ว่าง = เพิ่มในรอบนี้ หรือรอบก่อนทำไม่จบ
            $new = $row->import_hash === '';
            if (!$new && !$overwrite && $saved !== self::fingerprint($row->topic, $row->keywords, $row->detail)) {
                ++$result['kept'];
                continue;
            }
            $hash = self::sourceHash($zip, $article);
            if ($source === $hash && $saved === self::fingerprint($row->topic, $row->keywords, $row->detail)) {
                ++$result['same'];
                continue;
            }
            $detail = self::detail($zip, $article, $ids, $media, $result['missing']);
            $save = [
                'topic' => $article['topic'],
                'keywords' => $article['keywords'],
                'detail' => $detail,
                'import_hash' => $hash.'.'.self::fingerprint($article['topic'], $article['keywords'], $detail)
            ];
            if ($new) {
                $save['status'] = $status;
            }
            Article::store((int) $row->id, $save);
            ++$result[$new ? 'added' : 'updated'];
        }
        $result['missing'] = array_values(array_unique($result['missing']));

        return $result;
    }

    /**
     * อ่านและตรวจ manifest.json
     *
     * @param \ZipArchive $zip
     *
     * @return array [คีย์ => [topic, keywords, category, base, html]] ตามลำดับในไฟล์
     */
    private static function manifest(\ZipArchive $zip)
    {
        $manifest = json_decode((string) self::read($zip, 'manifest.json', self::MAX_TEXT), true);
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT || !is_array($manifest['articles'] ?? null)) {
            throw new \InvalidArgumentException(Language::get('The file is not a package of articles'));
        }
        if ((int) ($manifest['version'] ?? 0) !== self::VERSION) {
            throw new \InvalidArgumentException(Language::get('This package was made for another version of the system'));
        }
        $package = self::text($manifest['package'] ?? '', 40);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $package) || count($manifest['articles']) > self::MAX_ARTICLES) {
            throw new \InvalidArgumentException(Language::get('The file is not a package of articles'));
        }
        $result = [];
        foreach ($manifest['articles'] as $item) {
            $item = is_array($item) ? $item : [];
            $name = self::text($item['key'] ?? '', 50);
            $file = self::text($item['file'] ?? '', 200);
            $topic = self::text($item['topic'] ?? '', 190);
            $html = self::path($file) ? self::read($zip, $file, self::MAX_TEXT) : null;
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) || isset($result[$package.'/'.$name]) || $topic === '' || $html === null || trim($html) === '') {
                throw new \InvalidArgumentException(Language::get('The package is not complete').' : '.($topic === '' ? $name : $topic));
            }
            $result[$package.'/'.$name] = [
                'package' => $package,
                'topic' => $topic,
                'keywords' => self::text($item['keywords'] ?? '', 255),
                'category' => self::text($item['category'] ?? '', 100),
                'html' => $html
            ];
        }
        if (empty($result)) {
            throw new \InvalidArgumentException(Language::get('The file is not a package of articles'));
        }

        return $result;
    }

    /**
     * บทความที่เคยนำเข้า
     *
     * @param array $keys
     *
     * @return array [คีย์ => แถว]
     */
    private static function existing(array $keys)
    {
        $result = [];
        foreach (array_chunk($keys, 200) as $chunk) {
            $rows = \Kotchasan\Model::createQuery()
                ->select('id', 'topic', 'keywords', 'detail', 'import_key', 'import_hash')
                ->from('knowledge')
                ->where([['import_key', $chunk]])
                ->fetchAll();
            foreach ($rows as $row) {
                $row->import_hash = (string) $row->import_hash;
                $result[(string) $row->import_key] = $row;
            }
        }

        return $result;
    }

    /**
     * หมวดหมู่ตามชื่อ ชื่อที่ยังไม่มีถูกเพิ่มต่อท้าย
     *
     * @param array $articles
     *
     * @return array [ชื่อ => category_id]
     */
    private static function categories(array $articles)
    {
        $ids = [];
        $last = 0;
        foreach (\Helpdesk\Category\Model::map('knowledge', false) as $id => $item) {
            $ids += [trim((string) $item['topic']) => (string) $id];
            $last = max($last, (int) $id);
        }
        $db = \Kotchasan\DB::create();
        $result = [];
        foreach ($articles as $article) {
            $topic = $article['category'];
            if ($topic !== '' && !isset($ids[$topic])) {
                $ids[$topic] = (string) ++$last;
                $db->insert('category', ['type' => 'knowledge', 'category_id' => $ids[$topic], 'language' => '', 'topic' => $topic, 'color' => null, 'is_active' => 1]);
            }
            $result[$topic] = $topic === '' ? (string) (reset($ids) ?: '') : $ids[$topic];
        }

        return $result;
    }

    /**
     * เนื้อหาที่พร้อมบันทึก: ลิงก์ article:คีย์ เป็นที่อยู่ของบทความ รูปและวิดีโอเป็นไฟล์ของเว็บนี้
     *
     * @param \ZipArchive $zip
     * @param array $article
     * @param array $ids [คีย์ => ID]
     * @param array $media ไฟล์ที่บันทึกแล้วในรอบนี้ รูปที่ใช้หลายบทความจึงเก็บครั้งเดียว
     * @param array $missing
     *
     * @return string
     */
    private static function detail(\ZipArchive $zip, array $article, array $ids, array &$media, array &$missing)
    {
        $html = preg_replace_callback('/\bhref="article:([a-z0-9_-]+)"/', function ($match) use ($article, $ids, &$missing) {
            $key = $article['package'].'/'.$match[1];
            if (isset($ids[$key])) {
                return 'href="knowledge-article?id='.$ids[$key].'"';
            }
            $missing[] = 'article:'.$match[1];

            return '';
        }, $article['html']);
        $html = preg_replace_callback('/\b(src|poster)="([^":?#]+)"/', function ($match) use ($zip, &$media, &$missing) {
            $name = $match[2];
            if (!isset($media[$name])) {
                $data = self::path($name) ? (string) self::read($zip, $name, self::MAX_MEDIA) : '';
                $media[$name] = preg_match('/\.mp4$/i', $name) ? Html::storeVideo($data) : Html::store($data);
            }
            if ($media[$name] === '') {
                $missing[] = $name;

                return '';
            }

            return $match[1].'="'.$media[$name].'"';
        }, $html);

        return Html::clean($html);
    }

    /**
     * ลายเซ็นของต้นฉบับ: เปลี่ยนเมื่อข้อความ รูป หรือวิดีโอเปลี่ยน
     *
     * @param \ZipArchive $zip
     * @param array $article
     *
     * @return string
     */
    private static function sourceHash(\ZipArchive $zip, array $article)
    {
        preg_match_all('/\b(?:src|poster)="([^":?#]+)"/', $article['html'], $match);
        $parts = [$article['topic'], $article['keywords'], $article['html']];
        foreach (array_unique($match[1]) as $name) {
            $stat = $zip->statName($name);
            $parts[] = $name.':'.($stat ? $stat['size'].':'.$stat['crc'] : '');
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * ลายเซ็นของบทความที่บันทึกไว้ ใช้ดูว่ามีคนแก้ในเว็บนี้หรือยัง
     *
     * @param string $topic
     * @param string $keywords
     * @param string $detail
     *
     * @return string
     */
    private static function fingerprint($topic, $keywords, $detail)
    {
        return sha1($topic."\n".$keywords."\n".$detail);
    }

    /**
     * อ่านไฟล์ใน zip
     *
     * @param \ZipArchive $zip
     * @param string $name
     * @param int $limit
     *
     * @return string|null null ถ้าไม่มีหรือใหญ่เกิน
     */
    private static function read(\ZipArchive $zip, $name, $limit)
    {
        $stat = $zip->statName($name);
        if (!$stat || $stat['size'] > $limit) {
            return null;
        }
        // ขนาดใน stat มาจากหัวไฟล์ซึ่งปลอมได้ จึงอ่านไม่เกินขนาดนั้นบวกหนึ่งไบต์ ยาวกว่าแปลว่าหัวไฟล์โกหก
        // ห้ามส่งเพดาน ($limit) เป็นความยาว ZipArchive จองหน่วยความจำเท่าความยาวที่ขอทั้งก้อนและไม่คืน
        // บทความ 61 เรื่องจึงกินไปเรื่องละ 1 MB รูปละ 50 MB จนเกิน memory_limit
        $data = $zip->getFromName($name, $stat['size'] + 1);

        return $data === false || strlen($data) > $stat['size'] ? null : $data;
    }

    /**
     * ชื่อไฟล์ภายใน zip ที่รับ
     *
     * @param string $name
     *
     * @return bool
     */
    private static function path($name)
    {
        return preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\.(html|jpe?g|png|webp|gif|mp4)$#', $name) === 1;
    }

    /**
     * ข้อความบรรทัดเดียวจาก manifest
     *
     * @param mixed $value
     * @param int $length
     *
     * @return string
     */
    private static function text($value, $length)
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        // หน้าเขียนบทความเก็บหัวข้อแบบนี้ ทั้งสองทางจึงได้ข้อความเดียวกัน
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', \Kotchasan\Text::topic($value))), 0, $length);
    }
}
