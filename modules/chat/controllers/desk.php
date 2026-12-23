<?php
/**
 * @filesource modules/chat/controllers/desk.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Desk;

use Chat\Room\Model as Room;
use Gcms\Api as ApiController;
use Kotchasan\Http\Request;
use Kotchasan\Language;

/**
 * แชตฝั่งเจ้าหน้าที่
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * GET api/chat/desk/rooms?closed=
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function rooms(Request $request)
    {
        try {
            list($login, $error) = $this->begin($request, 'GET');
            if ($error) {
                return $error;
            }

            return $this->successResponse([
                'me' => (int) $login->id,
                'rooms' => \Chat\Desk\Model::rooms($request->get('closed')->toInt() === 1)
            ], 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * GET api/chat/desk/get?id=&after=
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function get(Request $request)
    {
        try {
            list($login, $error) = $this->begin($request, 'GET');
            if ($error) {
                return $error;
            }
            $room = $this->room($request->get('id')->toInt());
            if (!$room) {
                return $this->errorResponse('No data available', 404);
            }

            return $this->successResponse($this->state($room, $login, $request->get('after')->toInt()), 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * POST api/chat/desk/accept (id) รับแชต หรือรับช่วงต่อจากเจ้าหน้าที่คนอื่น
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function accept(Request $request)
    {
        return $this->act($request, function ($room, $login) use ($request) {
            // หน้าจอที่กดเห็นว่าใครดูแลอยู่ ถ้าเปลี่ยนไปแล้วต้องไม่แย่งโดยไม่รู้ตัว
            if ((int) $room->agent_id !== $request->post('agent_id')->toInt()
                || !Room::change($room, ['status' => Room::TALKING, 'agent_id' => (int) $login->id])) {
                return 'Another agent has already taken this chat';
            }
            Room::add($room->id, Room::SYSTEM, Language::replace('%s is now in the chat', $login->name));

            return '';
        });
    }

    /**
     * POST api/chat/desk/send (id, text, after)
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function send(Request $request)
    {
        return $this->act($request, function ($room, $login) use ($request) {
            $text = self::clean($request->post('text')->toString());
            if ($text === '') {
                return 'Please fill in';
            }
            if ((int) $room->status !== Room::TALKING || (int) $room->agent_id !== (int) $login->id) {
                return 'Please take this chat before replying';
            }
            Room::add($room->id, Room::AGENT, $text, (int) $login->id);

            return '';
        });
    }

    /**
     * POST api/chat/desk/close (id)
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function close(Request $request)
    {
        return $this->act($request, function ($room, $login) {
            if (!Room::change($room, ['status' => Room::CLOSED])) {
                return 'The chat has changed, please try again';
            }
            Room::add($room->id, Room::SYSTEM, Language::get('Our staff ended this chat. Send a new message if you need more help.'));
            \Index\Log\Model::add($room->id, 'chat', 'Save', 'Close chat : '.$room->id, $login->id);

            return '';
        });
    }

    /**
     * POST api/chat/desk/ticket (id, subject, category, priority) เปลี่ยนเป็น Ticket
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function ticket(Request $request)
    {
        return $this->act($request, function ($room, $login) use ($request) {
            if ((int) $room->helpdesk_id !== 0) {
                return 'This chat already has a ticket';
            }
            $save = [
                'subject' => mb_substr(\Kotchasan\Text::topic($request->post('subject')->toString()), 0, 150),
                'category' => $request->post('category')->filter('a-zA-Z0-9_-'),
                'priority' => $request->post('priority')->filter('a-zA-Z0-9_-')
            ];
            if ($save['subject'] === ''
                || !isset(\Helpdesk\Category\Model::map('category', false)[$save['category']])
                || !isset(\Helpdesk\Category\Model::map('ticketpriority', false)[$save['priority']])) {
                return 'Please fill in';
            }
            // จองไว้ก่อน กดซ้ำจึงไม่ได้สองใบ
            if (!Room::change($room, ['helpdesk_id' => -1])) {
                return 'This chat already has a ticket';
            }
            try {
                list($helpdesk_id, $ticket_no) = \Chat\Desk\Model::toTicket($room, $save, $login);
            } catch (\Exception $e) {
                \Kotchasan\DB::create()->update('chat', [['id', (int) $room->id]], ['helpdesk_id' => 0]);
                throw $e;
            }
            \Kotchasan\DB::create()->update('chat', [['id', (int) $room->id]], ['helpdesk_id' => $helpdesk_id]);
            Room::add($room->id, Room::SYSTEM, Language::replace((int) $room->member_id > 0
                ? 'Ticket %s was opened from this chat. You can follow it in My tickets.'
                : 'Ticket %s was opened from this chat. We will answer you by email.', $ticket_no));
            \Index\Log\Model::add($helpdesk_id, 'helpdesk', 'Save', 'New Ticket from chat : '.$ticket_no, $login->id);

            return '';
        });
    }

    /**
     * ตัดอักขระควบคุมและความยาวของข้อความ เก็บตามที่พิมพ์ หน้าเว็บแสดงเป็นข้อความธรรมดา
     *
     * @param string $text
     *
     * @return string
     */
    public static function clean($text)
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_convert_encoding((string) $text, 'UTF-8', 'UTF-8'));

        return trim(mb_substr((string) preg_replace('/[\x00-\x09\x0b-\x1f\x7f]+/', ' ', $text), 0, Room::MAX_TEXT));
    }

    /**
     * @param Request $request
     * @param string $method
     *
     * @return array [ผู้ใช้, คำตอบเมื่อทำไม่ได้]
     */
    private function begin(Request $request, $method)
    {
        ApiController::validateMethod($request, $method);
        if ($method === 'POST') {
            $this->validateCsrfToken($request);
        }
        $login = $this->authenticateRequest($request);
        if (!$login) {
            return [null, $this->errorResponse('Unauthorized', 401)];
        }
        if (!Room::ready() || !Room::isStaff($login)) {
            return [null, $this->errorResponse('Permission required', 403)];
        }

        return [$login, null];
    }

    /**
     * ห้องที่ลูกค้าส่งต่อมาแล้วเท่านั้น คำถามที่ถามระบบเฉย ๆ เจ้าหน้าที่ไม่เห็น
     *
     * @param int $id
     *
     * @return object|null
     */
    private function room($id)
    {
        $room = Room::get($id);

        return $room && (int) $room->status !== Room::BOT ? $room : null;
    }

    /**
     * ทำรายการกับห้องที่ยังไม่จบ
     *
     * @param Request $request
     * @param callable $callback คืนข้อความเมื่อทำไม่ได้
     *
     * @return \Kotchasan\Http\Response
     */
    private function act(Request $request, callable $callback)
    {
        try {
            list($login, $error) = $this->begin($request, 'POST');
            if ($error) {
                return $error;
            }
            if (!ApiController::isNotDemoMode($login)) {
                return $this->errorResponse('Unable to complete the transaction', 403);
            }
            $room = $this->room($request->post('id')->toInt());
            if (!$room) {
                return $this->errorResponse('No data available', 404);
            }
            if ((int) $room->status === Room::CLOSED) {
                return $this->errorResponse('This chat has ended', 409);
            }
            $message = $callback($room, $login);
            if ($message !== '') {
                return $this->errorResponse($message, 409);
            }

            return $this->successResponse($this->state(Room::get($room->id), $login, $request->post('after')->toInt()), 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * @param object $room
     * @param object $login
     * @param int $after
     *
     * @return array
     */
    private function state($room, $login, $after)
    {
        $messages = Room::messages($room->id, $after);
        if (!empty($messages) && (int) $room->status !== Room::CLOSED) {
            \Chat\Desk\Model::read($room, end($messages)['id']);
        }
        $agent = (int) $room->agent_id === 0 ? null : \Kotchasan\Model::createQuery()->select('name')->from('user')->where([['id', (int) $room->agent_id]])->first();
        $state = [
            'id' => (int) $room->id,
            'status' => (int) $room->status,
            'agent_id' => (int) $room->agent_id,
            'agent' => $agent ? (string) $agent->name : '',
            'is_mine' => (int) $room->agent_id === (int) $login->id ? 1 : 0,
            'helpdesk_id' => max(0, (int) $room->helpdesk_id),
            'customer' => \Chat\Desk\Model::customer($room),
            'online' => \Chat\Desk\Model::online($room),
            'messages' => $messages
        ];
        if ($after === 0) {
            $state['subject'] = trim(mb_substr((string) preg_replace('/\s+/u', ' ', Room::question($room)), 0, 100));
            $state['options'] = [
                'category' => \Helpdesk\Category\Model::toOptions('category'),
                'priority' => \Helpdesk\Category\Model::toOptions('ticketpriority')
            ];
        }

        return $state;
    }
}
