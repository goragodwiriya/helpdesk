<?php
/**
 * @filesource modules/knowledge/controllers/write.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Write;

use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Kotchasan\Language;
use Knowledge\Article\Model as Article;

/**
 * เขียนและแก้ไขบทความ เฉพาะเจ้าหน้าที่ของศูนย์ช่วยเหลือ
 *
 * GET  api/knowledge/write/get?id=&ticket=  ข้อมูลของแบบฟอร์ม (ticket = เริ่มจาก Ticket ที่ปิดแล้ว)
 * POST api/knowledge/write/save             บันทึก
 * POST api/knowledge/write/upload           อัปโหลดรูปจากตัวแก้ไขข้อความ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * ขนาดไฟล์รูปและความยาวเนื้อหาสูงสุด (ไบต์)
     */
    const MAX_IMAGE = 10485760;
    const MAX_DETAIL = 1048576;

    /**
     * ข้อมูลของแบบฟอร์ม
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
            if (!$login) {
                return $this->errorResponse('Unauthorized', 401);
            }
            if (!Article::isStaff($login) || !Article::ready()) {
                return $this->errorResponse('Permission required', 403);
            }

            $id = $request->get('id')->toInt();
            $ticket_id = $request->get('ticket')->toInt();
            $data = [
                'id' => 0,
                'topic' => '',
                'keywords' => '',
                'category' => '',
                'detail' => '',
                'status' => Article::DRAFT,
                'helpdesk_id' => 0,
                'ticket_no' => '',
                'reference' => []
            ];
            if ($id > 0) {
                $article = Article::get($id, $login);
                if (!$article) {
                    return $this->redirectResponse('/404', 'No data available', 404);
                }
                if (!Article::canEdit($article, $login)) {
                    return $this->errorResponse('Permission required', 403);
                }
                foreach (['id', 'topic', 'keywords', 'category', 'detail', 'status', 'helpdesk_id'] as $key) {
                    $data[$key] = is_int($data[$key]) ? (int) $article->{$key} : (string) $article->{$key};
                }
            } elseif ($ticket_id > 0) {
                $ticket = \Knowledge\Ticket\Model::get($ticket_id);
                if (!$ticket) {
                    return $this->errorResponse('An article can be created from a closed ticket only', 400);
                }
                $data = array_merge($data, \Knowledge\Ticket\Model::draft($ticket), [
                    'helpdesk_id' => (int) $ticket->id,
                    'ticket_no' => (string) $ticket->ticket_no
                ]);
            }
            $canPublish = Article::canPublish($login);
            $data['has_reference'] = empty($data['reference']) ? 0 : 1;
            // บทความจาก Ticket ต้องบันทึกเป็นฉบับร่างก่อนเสมอ
            $data['can_publish'] = $canPublish && ($data['id'] > 0 || $data['helpdesk_id'] === 0) ? 1 : 0;
            $status = [];
            foreach (Article::statuses() as $value => $text) {
                if ($value === Article::DRAFT || $data['can_publish'] === 1) {
                    $status[] = ['value' => $value, 'text' => $text];
                }
            }

            return $this->successResponse([
                'data' => $data,
                'options' => [
                    'category' => \Helpdesk\Category\Model::toOptions('knowledge'),
                    'status' => $status
                ]
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * บันทึกบทความ
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function save(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            $this->validateCsrfToken($request);
            $login = $this->authenticateRequest($request);
            if (!$login) {
                return $this->redirectResponse('/login', 'Unauthorized', 401);
            }
            if (!Article::isStaff($login) || !Article::ready()) {
                return $this->errorResponse('Permission required', 403);
            }
            if (!ApiController::isNotDemoMode($login)) {
                return $this->errorResponse('Unable to complete the transaction', 403);
            }

            $id = $request->post('id')->toInt();
            $article = null;
            if ($id > 0) {
                $article = Article::get($id, $login);
                if (!$article) {
                    return $this->errorResponse('No data available', 404);
                }
                if (!Article::canEdit($article, $login)) {
                    return $this->errorResponse('Permission required', 403);
                }
            }

            $save = [
                'topic' => mb_substr($request->post('topic')->topic(), 0, 190),
                'keywords' => mb_substr($request->post('keywords')->topic(), 0, 255),
                'category' => $request->post('category')->filter('a-zA-Z0-9_-'),
                'detail' => '',
                'status' => $request->post('status')->toInt()
            ];
            $errors = [];
            if ($save['topic'] === '') {
                $errors['topic'] = 'Please fill in';
            }
            if (!isset(\Helpdesk\Category\Model::map('knowledge', false)[$save['category']])) {
                $errors['category'] = 'Please select';
            }
            if (!isset(Article::statuses()[$save['status']])) {
                $errors['status'] = 'Please select';
            }
            $detail = $request->post('detail')->toString();
            if (strlen($detail) > self::MAX_DETAIL * 20) {
                $errors['detail'] = 'The content is too long';
            }
            if (!empty($errors)) {
                return $this->formErrorResponse($errors, 400);
            }
            // ทำความสะอาดหลังตรวจช่องอื่นแล้ว รูปที่วางมาในเนื้อหาถูกบันทึกเป็นไฟล์ในขั้นนี้
            $save['detail'] = \Knowledge\Html\Model::clean($detail);
            if (\Knowledge\Html\Model::text($save['detail']) === '' && strpos($save['detail'], '<img') === false) {
                return $this->formErrorResponse(['detail' => 'Please fill in'], 400);
            }
            if (strlen($save['detail']) > self::MAX_DETAIL) {
                return $this->formErrorResponse(['detail' => 'The content is too long'], 400);
            }

            $ticket = null;
            if ($id === 0) {
                $save['member_id'] = (int) $login->id;
                $ticket_id = $request->post('helpdesk_id')->toInt();
                $ticket = $ticket_id > 0 ? \Helpdesk\Detail\Model::get($ticket_id) : null;
                $save['helpdesk_id'] = $ticket ? (int) $ticket->id : 0;
            }
            if (!Article::canPublish($login) || $ticket) {
                $save['status'] = Article::DRAFT;
            }
            $saved = Article::store($id, $save);
            \Index\Log\Model::add($saved, 'knowledge', 'Save', ($id > 0 ? 'Edit' : 'Add').' article : '.$save['topic'], $login->id);

            return $this->redirectResponse($id > 0 ? '/knowledge-articles' : '/knowledge-write?id='.$saved, $save['status'] === Article::DRAFT ? 'Saved as a draft' : 'Saved successfully', 200, 1000);
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * อัปโหลดรูป
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function upload(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            // ตัวแก้ไขข้อความส่งหัวนี้แทน CSRF token เว็บอื่นส่งหัวนี้พร้อม cookie ของผู้ใช้ไม่ได้
            if ($request->getHeaderLine('X-Requested-With') !== 'XMLHttpRequest') {
                return $this->errorResponse('Invalid request', 400);
            }
            $login = $this->authenticateRequest($request);
            if (!$login) {
                return $this->errorResponse('Unauthorized', 401);
            }
            if (!Article::isStaff($login) || !Article::ready() || !ApiController::isNotDemoMode($login)) {
                return $this->errorResponse('Permission required', 403);
            }
            $file = $request->getUploadedFiles()['file'] ?? null;
            if (!$file || !$file->hasUploadFile()) {
                return $this->errorResponse($file && $file->hasError() ? $file->getErrorMessage() : 'No file uploaded', 400);
            }
            if ($file->getSize() > self::MAX_IMAGE) {
                return $this->errorResponse('The file size larger than the limit', 400);
            }
            $url = \Knowledge\Html\Model::store((string) file_get_contents($file->getTempFileName()));
            if ($url === '') {
                return $this->errorResponse(Language::get('The type of file is invalid'), 400);
            }

            return $this->successResponse(['url' => $url, 'name' => basename($url)], 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }
}
