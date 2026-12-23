<?php
/**
 * @filesource modules/helpdesk/models/dashboard.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Dashboard;

use Kotchasan\Database\Sql;

/**
 * ตัวเลขสรุปสำหรับหน้าแรก
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\Model
{
    /**
     * จำนวน Ticket ของผู้แจ้งรายนี้ แยกตามสถานะ [status => count]
     *
     * @param int $member_id
     *
     * @return array
     */
    public static function myCounts($member_id)
    {
        return self::countByStatus([['R.customer_id', (int) $member_id]]);
    }

    /**
     * จำนวน Ticket ทั้งระบบ แยกตามสถานะ (สำหรับผู้ดูแล)
     *
     * @return array
     */
    public static function allCounts()
    {
        return self::countByStatus();
    }

    /**
     * จำนวน Ticket ที่ Agent รายนี้เห็นในรายการ แยกตามสถานะ
     *
     * @param int $agent_id
     *
     * @return array
     */
    public static function agentCounts($agent_id)
    {
        return self::countByStatus(\Helpdesk\Tickets\Model::viewerWhere($agent_id), 'OR');
    }

    /**
     * จำนวน Ticket ที่ยังไม่ปิดและยังไม่มีคนรับ
     *
     * @return int
     */
    public static function unassigned()
    {
        return array_sum(self::countByStatus([
            ['R.agent_id', 0],
            ['R.status', '!=', (int) self::$cfg->helpdesk_closed_status]
        ]));
    }

    /**
     * จำนวน Ticket แยกตามสถานะ
     *
     * @param array $where
     * @param string $condition
     *
     * @return array
     */
    protected static function countByStatus(array $where = [], $condition = 'AND')
    {
        $query = static::createQuery()
            ->select('R.status', Sql::COUNT('R.id', 'count'))
            ->from('helpdesk R');
        if (!empty($where)) {
            $query->where($where, $condition);
        }
        $result = [];
        foreach ($query->groupBy('R.status')->fetchAll(true) as $item) {
            $result[(int) $item['status']] = (int) $item['count'];
        }

        return $result;
    }

    /**
     * จำนวน Ticket ที่เลยกำหนดส่งและยังไม่ปิดงาน
     *
     * @param int|null $agent_id จำกัดเฉพาะงานที่ Agent รายนี้เห็น (null = ทั้งระบบ)
     *
     * @return int
     */
    public static function overdue($agent_id = null)
    {
        $query = static::createQuery()
            ->select(Sql::COUNT('R.id', 'count'))
            ->from('helpdesk R')
            ->where([
                [Sql::DATE('R.due_date'), '<', date('Y-m-d')],
                ['R.status', '!=', (int) self::$cfg->helpdesk_closed_status]
            ]);
        if ($agent_id !== null) {
            $query->where(\Helpdesk\Tickets\Model::viewerWhere($agent_id), 'OR');
        }
        $row = $query->first();

        return empty($row->count) ? 0 : (int) $row->count;
    }

    /**
     * จำนวน Ticket ที่เปิดในแต่ละเดือน ย้อนหลัง $months เดือน
     *
     * คืนค่าเป็น "array ของ series" ตามที่ Now/js/GraphRenderer::setData() ต้องการ
     * [['name' => ชื่อชุดข้อมูล, 'data' => [['label' => .., 'value' => ..], ..]], ..]
     * รูปแบบ {labels, datasets} แบบ Chart.js ใช้กับ GraphComponent ไม่ได้
     *
     * @param int      $months
     * @param int|null $now    เวลาอ้างอิง (timestamp) null คือเวลาปัจจุบัน
     *
     * @return array
     */
    public static function monthly($months = 12, $now = null)
    {
        $months = max(1, min(24, (int) $months));
        // นับถอยหลังจากวันที่ 1 ถ้านับจากวันที่ 29-31 เดือนที่สั้นกว่าจะถูกปัดไปเป็นเดือนถัดไป
        $first = date('Y-m-01', $now === null ? time() : $now);
        $begin = date('Y-m-01', strtotime($first.' -'.($months - 1).' month'));
        $rows = static::createQuery()
            ->select(Sql::DATE_FORMAT('created_at', '%Y-%m', 'ym'), Sql::COUNT('id', 'count'))
            ->from('helpdesk')
            ->where([[Sql::DATE('created_at'), '>=', $begin]])
            ->groupBy('ym')
            ->fetchAll(true);

        $counts = [];
        foreach ($rows as $item) {
            $counts[$item['ym']] = (int) $item['count'];
        }
        $points = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $time = strtotime($first.' -'.$i.' month');
            $key = date('Y-m', $time);
            $points[] = [
                'label' => \Kotchasan\Language::get('MONTH_SHORT', null, (int) date('n', $time)).' '.date('y', $time),
                'value' => isset($counts[$key]) ? $counts[$key] : 0
            ];
        }

        return [
            [
                'name' => \Kotchasan\Language::get('Tickets'),
                'data' => $points
            ]
        ];
    }
}
