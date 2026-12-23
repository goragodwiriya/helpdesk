<?php
/**
 * @filesource modules/knowledge/controllers/index.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Index;

use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Kotchasan\Language;
use Knowledge\Article\Model as Article;

/**
 * หน้าอ่านคลังความรู้ เปิดได้โดยไม่ต้องเข้าระบบ
 *
 * GET  api/knowledge/index/get?q=&category=&page=  หน้าแรก หมวดหมู่ และผลการค้นหา
 * GET  api/knowledge/index/article?id=             อ่านบทความ
 * GET  api/knowledge/index/suggest?q=              บทความที่เกี่ยวข้อง (แบบฟอร์มเปิด Ticket)
 * POST api/knowledge/index/vote                    บทความนี้ช่วยได้หรือไม่
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * จำนวนบทความต่อหน้า
     */
    const PER_PAGE = 10;

    /**
     * หน้าแรก หมวดหมู่ หรือผลการค้นหา
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function get(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'GET');
            $login = $this->authenticateRequest($request);
            $status = Article::visible($login);
            $query = trim(mb_substr($request->get('q')->toString(), 0, 200));
            $category = $request->get('category')->filter('a-zA-Z0-9_-');
            $page = max(1, min(1000, $request->get('page')->toInt()));
            $topics = \Helpdesk\Category\Model::map('knowledge', false);

            $offset = ($page - 1) * self::PER_PAGE;
            if ($query !== '') {
                list($items, $total) = \Knowledge\Search\Model::find($query, $status, self::PER_PAGE, $offset, $category);
            } else {
                list($items, $total) = Article::published($status, $category, self::PER_PAGE, $offset);
            }
            foreach ($items as $i => $item) {
                $items[$i]['category_topic'] = \Helpdesk\Category\Model::topicOf($topics, $item['category']);
                unset($items[$i]['score']);
            }
            $isHome = $query === '' && $category === '';
            $url = function ($page) use ($query, $category) {
                return '/knowledge?'.http_build_query(array_filter(['q' => $query, 'category' => $category, 'page' => $page > 1 ? $page : null]), '', '&', PHP_QUERY_RFC3986);
            };
            $pages = (int) ceil($total / self::PER_PAGE);

            return $this->successResponse([
                'q' => $query,
                'category' => $category,
                'category_topic' => $category === '' ? '' : \Helpdesk\Category\Model::topicOf($topics, $category),
                'is_home' => $isHome ? 1 : 0,
                'is_search' => $query !== '' ? 1 : 0,
                'categories' => $isHome ? Article::categories($status) : [],
                'items' => $items,
                'total' => $total,
                'page' => $page,
                'pages' => $pages,
                'prev_url' => $page > 1 ? $url($page - 1) : '',
                'next_url' => $page < $pages ? $url($page + 1) : '',
                'is_login' => $login ? 1 : 0,
                'is_staff' => Article::isStaff($login) ? 1 : 0
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * อ่านบทความ ไม่มีสิทธิ์อ่านได้คำตอบเดียวกับไม่มีบทความ
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function article(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'GET');
            $login = $this->authenticateRequest($request);
            $article = Article::get($request->get('id')->toInt(), $login);
            if (!$article) {
                // ตอบ 200 (404 ทำให้หน้าเว็บแสดงข้อผิดพลาดของระบบแทน)
                return $this->successResponse(['found' => 0, 'is_login' => $login ? 1 : 0, 'is_staff' => 0, 'related' => []], 'Data retrieved successfully');
            }
            $isStaff = Article::isStaff($login);
            $status = (int) $article->status;
            if (!$isStaff && $status !== Article::DRAFT) {
                Article::increase($article->id, 'views');
            }
            $topics = \Helpdesk\Category\Model::map('knowledge', false);
            list($related) = Article::published(Article::visible($login), (string) $article->category, 5, 0, (int) $article->id);

            return $this->successResponse([
                'found' => 1,
                'id' => (int) $article->id,
                'topic' => (string) $article->topic,
                'category' => (string) $article->category,
                'category_topic' => \Helpdesk\Category\Model::topicOf($topics, $article->category),
                'detail' => (string) $article->detail,
                'updated_at' => $article->updated_at,
                'is_draft' => $status === Article::DRAFT ? 1 : 0,
                'is_members' => $status === Article::MEMBERS ? 1 : 0,
                'can_edit' => Article::canEdit($article, $login) ? 1 : 0,
                'is_login' => $login ? 1 : 0,
                'is_staff' => $isStaff ? 1 : 0,
                'related' => $related
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * บทความที่เกี่ยวข้องกับหัวเรื่องที่กำลังพิมพ์
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function suggest(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'GET');
            $login = $this->authenticateRequest($request);
            list($items) = \Knowledge\Search\Model::find($request->get('q')->toString(), Article::visible($login), 3);

            return $this->successResponse([
                'items' => array_map(function ($item) {
                    return ['id' => $item['id'], 'topic' => $item['topic']];
                }, $items)
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * ให้คะแนนบทความ นับครั้งเดียวต่อการเปิดเบราว์เซอร์หนึ่งครั้ง
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function vote(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            $this->validateCsrfToken($request);
            $login = $this->authenticateRequest($request);
            $article = Article::get($request->post('id')->toInt(), $login);
            if (!$article || (int) $article->status === Article::DRAFT) {
                return $this->errorResponse('No data available', 404);
            }
            if (session_status() !== PHP_SESSION_ACTIVE) {
                Request::startSecureSession();
            }
            if (empty($_SESSION['knowledge_vote'][(int) $article->id])) {
                $_SESSION['knowledge_vote'][(int) $article->id] = 1;
                Article::increase($article->id, $request->post('helpful')->toInt() === 1 ? 'helpful' : 'unhelpful');
            }

            return $this->successResponse([], Language::get('Thank you for your feedback'));
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }
}
