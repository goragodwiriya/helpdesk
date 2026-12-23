<?php
/**
 * @filesource modules/knowledge/controllers/import.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Import;

use Gcms\Api as ApiController;
use Knowledge\Article\Model as Article;
use Kotchasan\Http\Request;
use Kotchasan\Language;

/**
 * นำเข้าบทความทั้งชุดจากไฟล์ zip เฉพาะผู้ที่เผยแพร่บทความได้
 *
 * GET  api/knowledge/import/get   ข้อมูลของแบบฟอร์ม
 * POST api/knowledge/import/save  นำเข้า
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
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
            if (!Article::canPublish($login) || !Article::ready()) {
                return $this->errorResponse('Permission required', 403);
            }
            $status = [];
            foreach (Article::statuses() as $value => $text) {
                $status[] = ['value' => $value, 'text' => $text];
            }

            return $this->successResponse([
                'data' => [
                    'ready' => Model::ready() ? 1 : 0,
                    'status' => Article::DRAFT,
                    'max_size' => \Kotchasan\Text::formatFileSize(self::uploadLimit())
                ],
                'options' => ['status' => $status]
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * นำเข้า
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function save(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            // ไฟล์ใหญ่กว่า post_max_size PHP ทิ้งข้อมูลทั้งหมดรวมถึง token จึงต้องบอกสาเหตุก่อนตรวจ token
            if (empty($_POST) && empty($_FILES) && (int) $request->getHeaderLine('Content-Length') > self::uploadLimit()) {
                return $this->formErrorResponse(['package' => self::tooLarge()], 400);
            }
            $this->validateCsrfToken($request);
            $login = $this->authenticateRequest($request);
            if (!$login) {
                return $this->redirectResponse('/login', 'Unauthorized', 401);
            }
            if (!Article::canPublish($login) || !Article::ready() || !Model::ready()) {
                return $this->errorResponse('Permission required', 403);
            }
            if (!ApiController::isNotDemoMode($login)) {
                return $this->errorResponse('Unable to complete the transaction', 403);
            }
            $status = $request->post('status')->toInt();
            if (!isset(Article::statuses()[$status])) {
                return $this->formErrorResponse(['status' => 'Please select'], 400);
            }
            $file = $request->getUploadedFiles()['package'] ?? null;
            if (!$file || !$file->hasUploadFile()) {
                $large = $file && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);

                return $this->formErrorResponse(['package' => $large ? self::tooLarge() : 'Please select a file'], 400);
            }
            @set_time_limit(600);
            // นำเข้าใช้เวลานาน ปล่อย session ก่อน หน้าอื่นของผู้ใช้คนเดียวกันจึงไม่ต้องรอ
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            try {
                $result = Model::run($file->getTempFileName(), $status, (int) $login->id, $request->post('overwrite')->toBoolean());
            } catch (\InvalidArgumentException $e) {
                return $this->formErrorResponse(['package' => $e->getMessage()], 400);
            }
            \Index\Log\Model::add(0, 'knowledge', 'Save', 'Import articles : '.self::summary($result), $login->id);

            return $this->redirectResponse('/knowledge-articles', self::summary($result), 200, 1000);
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * ผลการนำเข้าเป็นข้อความ
     *
     * @param array $result
     *
     * @return string
     */
    public static function summary(array $result)
    {
        $text = [];
        foreach (['added' => 'Articles added', 'updated' => 'Articles updated', 'same' => 'Articles not changed', 'kept' => 'Articles kept because they were edited here'] as $key => $label) {
            if ($result[$key] > 0) {
                $text[] = Language::get($label).' '.$result[$key];
            }
        }
        if (!empty($result['missing'])) {
            $text[] = Language::get('Files or links not found').' '.count($result['missing']);
        }

        return implode(', ', $text);
    }

    /**
     * ขนาดไฟล์ที่เซิร์ฟเวอร์รับได้ (ไบต์)
     *
     * @return int
     */
    private static function uploadLimit()
    {
        $limits = [];
        foreach (['upload_max_filesize', 'post_max_size'] as $name) {
            $value = trim((string) ini_get($name));
            $size = (int) $value * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($value, -1))] ?? 1);
            if ($size > 0) {
                $limits[] = $size;
            }
        }

        return empty($limits) ? PHP_INT_MAX : min($limits);
    }

    /**
     * @return string
     */
    private static function tooLarge()
    {
        return Language::get('The file is larger than this server accepts').' ('.\Kotchasan\Text::formatFileSize(self::uploadLimit()).')';
    }
}
