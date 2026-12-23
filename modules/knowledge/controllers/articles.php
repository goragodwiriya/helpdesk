<?php
/**
 * @filesource modules/knowledge/controllers/articles.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Articles;

use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Knowledge\Article\Model as Article;

/**
 * ตารางจัดการบทความ (เจ้าหน้าที่ของศูนย์ช่วยเหลือ)
 *
 * GET  api/knowledge/articles         รายการ
 * POST api/knowledge/articles/action  ลบ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends \Gcms\Table
{
    /**
     * @var array
     */
    protected $allowedSortColumns = ['id', 'topic', 'category', 'status', 'views', 'helpful', 'updated_at'];

    /**
     * @param Request $request
     * @param object $login
     *
     * @return true|\Kotchasan\Http\Response
     */
    protected function checkAuthorization(Request $request, $login)
    {
        if (!Article::isStaff($login) || !Article::ready()) {
            return $this->errorResponse('Permission required', 403);
        }

        return true;
    }

    /**
     * @param Request $request
     * @param object $login
     *
     * @return array
     */
    protected function getCustomParams(Request $request, $login): array
    {
        return [
            'status' => $request->get('status')->filter('0-9'),
            'category' => $request->get('category')->filter('a-zA-Z0-9_-')
        ];
    }

    /**
     * @param array $params
     * @param object $login
     *
     * @return \Kotchasan\QueryBuilder\QueryBuilderInterface
     */
    protected function toDataTable(array $params, $login)
    {
        return Article::toDataTable($params);
    }

    /**
     * @param array $datas
     * @param object $login
     *
     * @return array
     */
    protected function formatDatas(array $datas, $login = null): array
    {
        $topics = \Helpdesk\Category\Model::map('knowledge', false);
        $statuses = Article::statuses();
        foreach ($datas as $item) {
            $item->category_topic = \Helpdesk\Category\Model::topicOf($topics, $item->category);
            $item->status_text = $statuses[(int) $item->status] ?? '';
            $item->writer = (string) $item->writer;
            $item->can_edit = Article::canEdit($item, $login) ? 1 : 0;
        }

        return $datas;
    }

    /**
     * @param array $params
     * @param object $login
     *
     * @return array
     */
    protected function getFilters(array $params, $login)
    {
        $status = [];
        foreach (Article::statuses() as $value => $text) {
            $status[] = ['value' => (string) $value, 'text' => $text];
        }

        return [
            'status' => $status,
            'category' => \Helpdesk\Category\Model::toOptions('knowledge', false)
        ];
    }

    /**
     * POST api/knowledge/articles/action (action=edit) เปิดหน้าแก้ไข
     *
     * @param Request $request
     * @param object $login
     *
     * @return \Kotchasan\Http\Response
     */
    protected function handleEditAction(Request $request, $login)
    {
        return $this->redirectResponse('/knowledge-write?id='.$request->post('id')->toInt());
    }

    /**
     * POST api/knowledge/articles/action (action=delete)
     *
     * @param Request $request
     * @param object $login
     *
     * @return \Kotchasan\Http\Response
     */
    protected function handleDeleteAction(Request $request, $login)
    {
        if (!ApiController::isNotDemoMode($login)) {
            return $this->errorResponse('Unable to complete the transaction', 403);
        }
        $article = Article::get($request->post('id')->toInt(), $login);
        if (!$article) {
            return $this->errorResponse('No data available', 404);
        }
        if (!Article::canEdit($article, $login)) {
            return $this->errorResponse('Permission required', 403);
        }
        Article::remove($article->id);
        \Index\Log\Model::add($article->id, 'knowledge', 'Delete', 'Delete article : '.$article->topic, $login->id);

        return $this->redirectResponse('reload', 'Deleted successfully', 200, 0, 'table');
    }
}
