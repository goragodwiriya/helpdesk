<?php
/**
 * @filesource modules/knowledge/models/article.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Article;

use Gcms\Api as ApiController;
use Kotchasan\Database\Sql;
use Kotchasan\Language;

/**
 * บทความในคลังความรู้ และสิทธิ์อ่านกับแก้ไข
 *
 * - ฉบับร่าง เห็นเฉพาะเจ้าหน้าที่ของศูนย์ช่วยเหลือ
 * - เจ้าหน้าที่ (helpdesk_agent) เขียนฉบับร่าง และแก้หรือลบฉบับร่างของตัวเองได้
 * - ผู้ดูแลศูนย์ช่วยเหลือ (can_manage_helpdesk) เผยแพร่ แก้ และลบได้ทุกบทความ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    const DRAFT = 0;
    const PUBLISHED = 1;
    const MEMBERS = 2;

    /**
     * ฐานข้อมูลมีตารางของโมดูลแล้วหรือยัง (อัปเดตไฟล์แล้วแต่ยังไม่ได้ปรับรุ่น)
     *
     * @return bool
     */
    public static function ready()
    {
        return !empty(self::$cfg->knowledge_ready);
    }

    /**
     * สถานะที่แสดงในหน้ารวมและผลการค้นหาของผู้ใช้คนนี้ ไม่มีฉบับร่างเสมอ
     *
     * @param object|null $login
     *
     * @return array
     */
    public static function visible($login)
    {
        return $login ? [self::PUBLISHED, self::MEMBERS] : [self::PUBLISHED];
    }

    /**
     * เจ้าหน้าที่ของศูนย์ช่วยเหลือ
     *
     * @param object|null $login
     *
     * @return bool
     */
    public static function isStaff($login)
    {
        return $login && ApiController::hasPermission($login, ['can_manage_helpdesk', 'helpdesk_agent']) ? true : false;
    }

    /**
     * ผู้ที่เผยแพร่บทความได้
     *
     * @param object|null $login
     *
     * @return bool
     */
    public static function canPublish($login)
    {
        return $login && ApiController::hasPermission($login, 'can_manage_helpdesk') ? true : false;
    }

    /**
     * @param object $article
     * @param object|null $login
     *
     * @return bool
     */
    public static function canEdit($article, $login)
    {
        if (self::canPublish($login)) {
            return true;
        }

        return self::isStaff($login) && (int) $article->status === self::DRAFT && (int) $article->member_id === (int) $login->id;
    }

    /**
     * ชื่อของสถานะ
     *
     * @return array
     */
    public static function statuses()
    {
        return [
            self::DRAFT => Language::get('Draft'),
            self::PUBLISHED => Language::get('Published, anyone can read'),
            self::MEMBERS => Language::get('Published, members only')
        ];
    }

    /**
     * อ่านบทความที่ $login มีสิทธิ์อ่าน ไม่มีสิทธิ์ได้ผลเหมือนไม่มีบทความ
     *
     * @param int $id
     * @param object|null $login
     *
     * @return object|null
     */
    public static function get($id, $login)
    {
        if ((int) $id < 1 || !self::ready()) {
            return null;
        }
        $article = \Kotchasan\Model::createQuery()
            ->select('id', 'category', 'topic', 'keywords', 'detail', 'status', 'views', 'helpful', 'unhelpful', 'helpdesk_id', 'member_id', 'created_at', 'updated_at')
            ->from('knowledge')
            ->where([['id', (int) $id]])
            ->first();
        if (!$article) {
            return null;
        }

        return in_array((int) $article->status, self::visible($login), true) || self::isStaff($login) ? $article : null;
    }

    /**
     * รายการบทความที่เผยแพร่ เรียงตามยอดอ่าน
     *
     * @param array $status
     * @param string $category
     * @param int $limit
     * @param int $offset
     * @param int $except ID ที่ไม่ต้องแสดง
     *
     * @return array [รายการ, จำนวนทั้งหมด]
     */
    public static function published(array $status, $category = '', $limit = 10, $offset = 0, $except = 0)
    {
        if (!self::ready()) {
            return [[], 0];
        }
        $where = [['status', $status]];
        if ($category !== '') {
            $where[] = ['category', $category];
        }
        if ($except > 0) {
            $where[] = ['id', '!=', (int) $except];
        }
        $count = \Kotchasan\Model::createQuery()->select(Sql::COUNT('id', 'count'))->from('knowledge')->where($where)->first();
        $rows = \Kotchasan\Model::createQuery()
            ->select('id', 'topic', 'category', 'detail', 'updated_at')
            ->from('knowledge')
            ->where($where)
            ->orderBy('views', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit((int) $limit, (int) $offset)
            ->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => (int) $row->id,
                'topic' => (string) $row->topic,
                'category' => (string) $row->category,
                'updated_at' => $row->updated_at,
                'excerpt' => \Knowledge\Search\Model::excerpt($row->detail)
            ];
        }

        return [$result, $count ? (int) $count->count : 0];
    }

    /**
     * จำนวนบทความที่อ่านได้ของแต่ละหมวดหมู่ เฉพาะหมวดหมู่ที่มีบทความ
     *
     * @param array $status
     *
     * @return array
     */
    public static function categories(array $status)
    {
        if (!self::ready()) {
            return [];
        }
        $rows = \Kotchasan\Model::createQuery()
            ->select('category', Sql::COUNT('id', 'count'))
            ->from('knowledge')
            ->where([['status', $status]])
            ->groupBy('category')
            ->fetchAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row->category] = (int) $row->count;
        }
        $result = [];
        foreach (\Helpdesk\Category\Model::map('knowledge') as $id => $item) {
            if (!empty($counts[(string) $id])) {
                $result[] = ['category' => (string) $id, 'topic' => $item['topic'], 'count' => $counts[(string) $id]];
            }
        }

        return $result;
    }

    /**
     * บันทึกบทความ พร้อมข้อความสำหรับค้นหา
     *
     * @param int $id 0 = บทความใหม่
     * @param array $save topic keywords detail category status และ (เฉพาะใหม่) helpdesk_id member_id
     *
     * @return int
     */
    public static function store($id, array $save)
    {
        $save['updated_at'] = date('Y-m-d H:i:s');
        $save['search_topic'] = \Knowledge\Search\Model::normalize($save['topic'].' '.$save['keywords']);
        $save['search_text'] = $save['search_topic'].' '.\Knowledge\Search\Model::normalize(\Knowledge\Html\Model::text($save['detail']));
        $db = \Kotchasan\DB::create();
        if ($id > 0) {
            $before = self::images($id);
            $db->update('knowledge', ['id', (int) $id], $save);
            self::removeImages(array_diff($before, \Knowledge\Html\Model::images($save['detail'])));

            return (int) $id;
        }
        $save['created_at'] = $save['updated_at'];

        return (int) $db->insert('knowledge', $save);
    }

    /**
     * ลบบทความพร้อมรูป
     *
     * @param int $id
     *
     * @return void
     */
    public static function remove($id)
    {
        $images = self::images($id);
        \Kotchasan\DB::create()->delete('knowledge', [['id', (int) $id]]);
        self::removeImages($images);
    }

    /**
     * รูปของบทความที่บันทึกไว้
     *
     * @param int $id
     *
     * @return array
     */
    private static function images($id)
    {
        $row = \Kotchasan\Model::createQuery()->select('detail')->from('knowledge')->where([['id', (int) $id]])->first();

        return $row ? \Knowledge\Html\Model::images($row->detail) : [];
    }

    /**
     * ลบรูปที่ไม่มีบทความไหนใช้แล้ว
     *
     * @param array $names
     *
     * @return void
     */
    private static function removeImages(array $names)
    {
        foreach ($names as $name) {
            $used = \Kotchasan\Model::createQuery()->select('id')->from('knowledge')->where([['detail', 'LIKE', '%'.$name.'%']])->first();
            if (!$used) {
                @unlink(ROOT_PATH.DATA_FOLDER.\Knowledge\Html\Model::FOLDER.$name);
            }
        }
    }

    /**
     * นับยอดอ่านหรือคะแนน
     *
     * @param int $id
     * @param string $column views helpful unhelpful
     *
     * @return void
     */
    public static function increase($id, $column)
    {
        if (in_array($column, ['views', 'helpful', 'unhelpful'], true)) {
            $db = \Kotchasan\DB::create();
            $db->raw('UPDATE `'.$db->getTableName('knowledge').'` SET `'.$column.'` = `'.$column.'` + 1 WHERE `id` = '.(int) $id);
        }
    }

    /**
     * Query ของตารางจัดการบทความ
     *
     * @param array $params
     *
     * @return \Kotchasan\QueryBuilder\QueryBuilderInterface
     */
    public static function toDataTable(array $params)
    {
        $where = [];
        if (isset($params['status']) && $params['status'] !== '') {
            $where[] = ['K.status', (int) $params['status']];
        }
        if (!empty($params['category'])) {
            $where[] = ['K.category', $params['category']];
        }
        $query = \Kotchasan\Model::createQuery()
            ->select('K.id', 'K.topic', 'K.category', 'K.status', 'K.views', 'K.helpful', 'K.unhelpful', 'K.member_id', 'U.name writer', 'K.updated_at')
            ->from('knowledge K')
            ->join('user U', [['U.id', 'K.member_id']], 'LEFT')
            ->where($where);
        if (!empty($params['search'])) {
            $query->where([
                ['K.topic', 'LIKE', '%'.$params['search'].'%'],
                ['K.search_text', 'LIKE', '%'.\Knowledge\Search\Model::normalize($params['search']).'%']
            ], 'OR');
        }

        return $query;
    }
}
