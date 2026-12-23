<?php
/**
 * @filesource modules/helpdesk/controllers/answer.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Answer;

use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Kotchasan\Language;

/**
 * หน้ายืนยันของปุ่มในอีเมล เปิดได้โดยไม่ต้องเข้าระบบ สิทธิ์มาจากลายเซ็นของลิงก์
 *
 * GET  api/helpdesk/answer/get   ข้อมูลสำหรับแสดง ไม่เปลี่ยนแปลงอะไร
 * POST api/helpdesk/answer/save  บันทึกคำตอบ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function get(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'GET');

            $token = $request->get('t')->toString();
            list($action, $ticket, $error, $done) = Model::check($token);
            $solved = $action === Model::SOLVED;
            if ($done) {
                $message = 'Thank you, your answer has been saved';
            } elseif ($error !== '') {
                $message = $error;
            } elseif ($solved) {
                $message = 'Press the button to confirm that your problem has been solved. The ticket will be closed.';
            } else {
                $message = 'Press the button to tell our staff that the problem is not solved yet.';
            }

            // ลิงก์ที่ใช้ไม่ได้ตอบ 200 พร้อมเหตุผล (401/403 ทำให้หน้าเว็บพาไปหน้าเข้าระบบ)
            return $this->successResponse([
                'data' => [
                    't' => $error === '' ? $token : '',
                    'can_answer' => $error === '' ? 1 : 0,
                    'is_solved' => $solved ? 1 : 0,
                    'ticket_no' => $ticket ? (string) $ticket->ticket_no : '',
                    'subject' => $ticket ? (string) $ticket->subject : '',
                    'message' => Language::get($message)
                ]
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function save(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            $this->validateCsrfToken($request);

            if (!empty(self::$cfg->demo_mode)) {
                return $this->errorResponse('Unable to complete the transaction', 403);
            }

            list($action, $ticket, $error) = Model::check($request->post('t')->toString());
            if ($error !== '') {
                return $this->errorResponse(Language::get($error), 400);
            }
            Model::save($action, $ticket, $request->post('comment')->textarea());

            return $this->redirectResponse('reload', 'Thank you, your answer has been saved', 200, 0, 'form');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }
}
