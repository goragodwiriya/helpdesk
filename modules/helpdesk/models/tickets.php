<?php
/**
 * @filesource modules/helpdesk/models/tickets.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Tickets;

use Kotchasan\Database\Sql;

/**
 * Query รายการ Ticket ใช้ร่วมกันทั้งหน้า "Ticket ของฉัน" และ "Ticket (เจ้าหน้าที่)"
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\Model
{
    /**
     * Query พื้นฐานของรายการ Ticket
     *
     * เงื่อนไขที่รองรับใน $params
     * customer_id  จำกัดเฉพาะ Ticket ของผู้แจ้งรายนี้
     * agent_id     จำกัดเฉพาะ Ticket ที่ Agent รายนี้เป็นเจ้าของ หรือเคยตอบไว้
     * viewer_id    เฉพาะงานที่เจ้าหน้าที่คนนี้เห็น (งานของตัวเองและงานที่ยังไม่มีคนรับ)
     * unassigned   1 = เฉพาะงานที่ยังไม่มีผู้รับผิดชอบ
     * status priority category from to search overdue
     *
     * @param array $params
     *
     * @return \Kotchasan\QueryBuilder\QueryBuilderInterface
     */
    public static function toDataTable($params)
    {
        $where = [];
        if (!empty($params['customer_id'])) {
            $where[] = ['R.customer_id', (int) $params['customer_id']];
        }
        if (!empty($params['priority'])) {
            $where[] = ['R.priority', $params['priority']];
        }
        if (!empty($params['status'])) {
            $where[] = ['R.status', (int) $params['status']];
        }
        if (!empty($params['category'])) {
            $where[] = ['R.category', $params['category']];
        }
        if (!empty($params['from'])) {
            $where[] = [Sql::DATE('R.created_at'), '>=', $params['from']];
        }
        if (!empty($params['to'])) {
            $where[] = [Sql::DATE('R.created_at'), '<=', $params['to']];
        }
        if (!empty($params['unassigned'])) {
            $where[] = ['R.agent_id', 0];
        }
        if (!empty($params['overdue'])) {
            $where[] = ['R.due_date', '!=', null];
            $where[] = [Sql::DATE('R.due_date'), '<', date('Y-m-d')];
            $where[] = ['R.status', '!=', (int) self::$cfg->helpdesk_closed_status];
        }

        $query = static::createQuery()
            ->select(
                'R.id',
                'R.ticket_no',
                'R.customer_id',
                \Helpdesk\Inbound\Model::customerColumn(),
                'R.agent_id',
                'A.name agent',
                'R.subject',
                'R.category',
                'R.priority',
                'R.status',
                'R.due_date',
                'R.created_at',
                'R.updated_at'
            )
            ->from('helpdesk R')
            ->join('user C', [['C.id', 'R.customer_id']], 'LEFT')
            ->join('user A', [['A.id', 'R.agent_id']], 'LEFT')
            ->where($where);

        if (!empty($params['search'])) {
            $keyword = '%'.$params['search'].'%';
            $search = [
                ['R.ticket_no', 'LIKE', $keyword],
                ['R.subject', 'LIKE', $keyword],
                ['C.name', 'LIKE', $keyword]
            ];
            if (\Helpdesk\Inbound\Model::ready()) {
                $search[] = ['R.guest_name', 'LIKE', $keyword];
                $search[] = ['R.guest_email', 'LIKE', $keyword];
            }
            $query->where($search, 'OR');
        }

        // Agent เห็นงานที่ตัวเองเป็นเจ้าของ หรือเคยตอบไว้ (ของเดิมนับจากการตอบเท่านั้น)
        if (!empty($params['agent_id'])) {
            $query->where(self::agentWhere($params['agent_id']), 'OR');
        }
        if (!empty($params['viewer_id'])) {
            $query->where(self::viewerWhere($params['viewer_id']), 'OR');
        }

        return $query;
    }

    /**
     * เงื่อนไข (OR) ของงานที่เจ้าหน้าที่รายนี้เห็น คืองานของตัวเอง และงานที่ยังไม่ปิดซึ่งไม่มีคนรับ
     * ตัวเลขในหน้าแรกใช้เงื่อนไขเดียวกัน จึงตรงกับรายการที่กดเข้าไปดู
     *
     * @param int $agent_id
     *
     * @return array
     */
    public static function viewerWhere($agent_id)
    {
        $where = self::agentWhere($agent_id);
        $where[] = Sql::create('(R.`agent_id` = 0 AND R.`status` != '.(int) self::$cfg->helpdesk_closed_status.')');

        return $where;
    }

    /**
     * เงื่อนไข (OR) ของงานที่เจ้าหน้าที่รายนี้เป็นเจ้าของหรือเคยตอบ ตาราง helpdesk ใช้ชื่อย่อ R
     *
     * @param int $agent_id
     *
     * @return array
     */
    public static function agentWhere($agent_id)
    {
        $agent_id = (int) $agent_id;
        $statusTable = \Kotchasan\DB::create()->getTableName('helpdesk_status');

        return [
            ['R.agent_id', $agent_id],
            Sql::create('EXISTS(SELECT 1 FROM `'.$statusTable.'` S WHERE S.`helpdesk_id` = R.`id` AND S.`agent_id` = '.$agent_id.')')
        ];
    }
}
