<?php
/**
 * @filesource modules/chat/controllers/index.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Index;

use Chat\Room\Model as Room;
use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Kotchasan\Language;

/**
 * แชตฝั่งลูกค้า ใช้ได้โดยไม่ต้องเข้าระบบ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * คุกกี้ที่เก็บรหัสลับของห้อง สคริปต์ในหน้าเว็บอ่านไม่ได้
     */
    const COOKIE = 'helpdesk_chat';

    /**
     * GET api/chat/index/get?after=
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
            if (!Room::enabled() || Room::isStaff($login)) {
                return $this->successResponse(['enabled' => 0], 'Data retrieved successfully');
            }
            $room = Room::byToken($this->token(), $login);
            if ($room) {
                Room::seen($room);
            }

            return $this->successResponse($this->state($room, $login, $request->get('after')->toInt()), 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * POST api/chat/index/send (text, after)
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function send(Request $request)
    {
        try {
            list($login, $error) = $this->begin($request);
            if ($error) {
                return $error;
            }
            $text = $this->text($request, 'text');
            if ($text === '') {
                return $this->formErrorResponse(['text' => 'Please fill in'], 400);
            }
            $room = $this->room($request, $login);
            if (!$room || Room::tooFast($room->id)) {
                return $this->errorResponse('Too many messages, please wait a moment and try again', 429);
            }
            Room::add($room->id, Room::CUSTOMER, $text);
            if ((int) $room->status === Room::BOT) {
                // สมาชิกนับรายคน ผู้ที่ไม่ได้เข้าระบบนับตามที่อยู่
                $visitor = Room::visitor($login ? 'member|'.(int) $login->id : $request->getClientIp());
                list($answer, $data) = \Chat\Bot\Model::answer($text, $login, $visitor);
                $now = Room::get($room->id);
                if ($now && (int) $now->status === Room::BOT) {
                    // ระหว่างรอคำตอบ ลูกค้าอาจขอเจ้าหน้าที่จากอีกแท็บแล้ว
                    Room::add($room->id, Room::SYSTEM, $answer, 0, $data);
                }
            }

            return $this->successResponse($this->state(Room::get($room->id), $login, $request->post('after')->toInt()), 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * POST api/chat/index/handoff (name, email, text, after) ขอคุยกับเจ้าหน้าที่
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function handoff(Request $request)
    {
        try {
            list($login, $error) = $this->begin($request);
            if ($error) {
                return $error;
            }
            $text = $this->text($request, 'text');
            $name = trim(mb_substr(\Kotchasan\Text::topic($request->post('name')->toString()), 0, 100));
            $email = trim($request->post('email')->toString());
            $room = Room::byToken($this->token(), $login);
            if ($room && in_array((int) $room->status, [Room::WAITING, Room::TALKING], true)) {
                return $this->successResponse($this->state($room, $login, $request->post('after')->toInt()), 'Saved successfully');
            }
            $errors = [];
            if (!$login) {
                if ($name === '') {
                    $errors['name'] = 'Please fill in';
                }
                if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors['email'] = 'Invalid data';
                }
            }
            if ($text === '' && (!$room || (int) $room->status === Room::CLOSED || (int) $room->customer_last_id === 0)) {
                $errors['text'] = 'Please fill in';
            }
            if (!empty($errors)) {
                return $this->formErrorResponse($errors, 400);
            }
            $room = $this->room($request, $login);
            if (!$room || Room::tooFast($room->id) || Room::tooManyRequests($room)) {
                return $this->errorResponse('Too many messages, please wait a moment and try again', 429);
            }
            if ($text !== '') {
                Room::add($room->id, Room::CUSTOMER, $text);
            }
            $changed = Room::change($room, [
                'status' => Room::WAITING,
                'waiting_at' => date('Y-m-d H:i:s'),
                'name' => $login ? '' : $name,
                'email' => $login ? '' : $email
            ]);
            $room = Room::get($room->id);
            if ($changed) {
                Room::add($room->id, Room::SYSTEM, Language::get($login
                    ? 'Your request was sent to our staff. Please wait here, or leave a message and come back later.'
                    : 'Your request was sent to our staff. Please wait here. If you leave, we can answer you by email.'));
                \Chat\Notify\Model::send($room, Room::question($room));
            }

            return $this->successResponse($this->state(Room::get($room->id), $login, $request->post('after')->toInt()), 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * POST api/chat/index/end จบการสนทนา ข้อความถัดไปเริ่มห้องใหม่
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function end(Request $request)
    {
        try {
            list($login, $error) = $this->begin($request);
            if ($error) {
                return $error;
            }
            $room = Room::byToken($this->token(), $login);
            if ($room && in_array((int) $room->status, [Room::WAITING, Room::TALKING], true) && Room::change($room, ['status' => Room::CLOSED])) {
                Room::add($room->id, Room::SYSTEM, Language::get('The customer ended the chat'));
            }
            $this->remember('');

            return $this->successResponse($this->state(null, $login, 0), 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * ตรวจคำขอที่เขียนข้อมูล
     *
     * @param Request $request
     *
     * @return array [ผู้ใช้, คำตอบเมื่อทำไม่ได้]
     */
    private function begin(Request $request)
    {
        ApiController::validateMethod($request, 'POST');
        $this->validateCsrfToken($request);
        $login = $this->authenticateRequest($request);
        if (!Room::enabled() || Room::isStaff($login)) {
            return [$login, $this->errorResponse('The chat is not available', 403)];
        }

        return [$login, null];
    }

    /**
     * ห้องปัจจุบัน เปิดห้องใหม่ถ้ายังไม่มีหรือจบไปแล้ว
     *
     * @param Request $request
     * @param object|null $login
     *
     * @return object|null
     */
    private function room(Request $request, $login)
    {
        $room = Room::byToken($this->token(), $login);
        if (!$room || (int) $room->status === Room::CLOSED) {
            list($room, $token) = Room::create($login, $request->getClientIp());
            if ($room) {
                $this->remember($token);
            }
        }

        return $room;
    }

    /**
     * ข้อความจากฟอร์ม
     *
     * @param Request $request
     * @param string $key
     *
     * @return string
     */
    private function text(Request $request, $key)
    {
        return \Chat\Desk\Controller::clean($request->post($key)->toString());
    }

    /**
     * ข้อมูลที่ส่งให้ลูกค้า
     *
     * @param object|null $room
     * @param object|null $login
     * @param int $after
     *
     * @return array
     */
    private function state($room, $login, $after)
    {
        return [
            'enabled' => 1,
            'greeting' => \Chat\Bot\Model::greeting(),
            'is_login' => $login ? 1 : 0,
            'ai' => \Chat\Ai\Model::enabled() ? 1 : 0,
            'room' => $room ? (int) $room->id : 0,
            'status' => $room ? (int) $room->status : Room::BOT,
            'messages' => $room ? Room::messages($room->id, $after) : []
        ];
    }

    /**
     * @return string
     */
    private function token()
    {
        $token = $_COOKIE[self::COOKIE] ?? '';

        return is_string($token) ? $token : '';
    }

    /**
     * @param string $token ค่าว่าง = ลบ
     */
    private function remember($token)
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, $token, [
                'expires' => $token === '' ? time() - 3600 : time() + 30 * 86400,
                'path' => '/',
                'secure' => Request::isCurrentHttps(),
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        }
        $_COOKIE[self::COOKIE] = $token;
    }
}
