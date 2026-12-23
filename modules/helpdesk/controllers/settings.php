<?php
/**
 * @filesource modules/helpdesk/controllers/settings.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Settings;

use Gcms\Api as ApiController;
use Gcms\Config;
use Kotchasan\Http\Request;
use Kotchasan\Language;

/**
 * GET  api/helpdesk/settings/get   อ่านค่ากำหนดของโมดูล
 * POST api/helpdesk/settings/save  บันทึกค่ากำหนด
 * POST api/helpdesk/settings/testinbox  ลองเชื่อมต่อกล่องเมล
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends ApiController
{
    /**
     * อ่านค่ากำหนด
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
            if (!ApiController::hasPermission($login, 'can_config')) {
                return $this->errorResponse('Permission required', 403);
            }

            return $this->successResponse([
                'data' => [
                    'helpdesk_first_status' => (int) self::$cfg->helpdesk_first_status,
                    'helpdesk_closed_status' => (int) self::$cfg->helpdesk_closed_status,
                    'helpdesk_reopened_status' => (int) self::$cfg->helpdesk_reopened_status,
                    'helpdesk_prefix' => (string) self::$cfg->helpdesk_prefix,
                    'helpdesk_no' => (string) self::$cfg->helpdesk_no,
                    'helpdesk_w' => (int) self::$cfg->helpdesk_w,
                    'helpdesk_sla_days' => (int) self::$cfg->helpdesk_sla_days,
                    'helpdesk_mail_user' => (string) self::$cfg->helpdesk_mail_user,
                    'helpdesk_mail_agent' => (string) self::$cfg->helpdesk_mail_agent,
                    'file_types' => implode(', ', self::$cfg->helpdesk_img_typies)
                ] + self::inbox() + [
                    'chat_ready' => \Chat\Room\Model::ready() ? 1 : 0,
                    'chat_enabled' => \Chat\Room\Model::enabled() ? 1 : 0,
                    'chat_greeting' => (string) self::$cfg->chat_greeting
                ] + self::chatAi(),
                'options' => [
                    'helpdesk_first_status' => \Helpdesk\Category\Model::toOptions('ticketstatus', false),
                    'helpdesk_closed_status' => \Helpdesk\Category\Model::toOptions('ticketstatus', false),
                    'helpdesk_reopened_status' => \Helpdesk\Category\Model::toOptions('ticketstatus', false)
                ]
            ], 'Settings retrieved');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * บันทึกค่ากำหนด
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
            if (!ApiController::canModify($login, ['can_config'])) {
                return $this->errorResponse('Permission required', 403);
            }

            $statuses = \Helpdesk\Category\Model::map('ticketstatus', false);
            $errors = [];
            $first = $request->post('helpdesk_first_status')->toInt();
            $closed = $request->post('helpdesk_closed_status')->toInt();
            $reopened = $request->post('helpdesk_reopened_status')->toInt();
            foreach ([
                'helpdesk_first_status' => $first,
                'helpdesk_closed_status' => $closed,
                'helpdesk_reopened_status' => $reopened
            ] as $key => $value) {
                if (!isset($statuses[$value])) {
                    $errors[$key] = 'Please select';
                }
            }
            if (empty($errors) && $first === $closed) {
                $errors['helpdesk_closed_status'] = Language::get('The initial status and the closing status must not be the same');
            }
            $config = Config::load(ROOT_PATH.'settings/config.php');
            if (\Helpdesk\Inbound\Model::ready() && $request->post('helpdesk_inbox_host')->exists()) {
                $errors += self::saveInbox($request, $config);
            }
            if (!empty($errors)) {
                return $this->formErrorResponse($errors, 400);
            }

            $config->helpdesk_first_status = $first;
            $config->helpdesk_closed_status = $closed;
            // ของเดิมมีช่องนี้ในฟอร์มแต่ลืมบันทึก
            $config->helpdesk_reopened_status = $reopened;
            $config->helpdesk_prefix = $request->post('helpdesk_prefix')->topic();
            $config->helpdesk_no = $request->post('helpdesk_no')->topic();
            $config->helpdesk_w = max(100, $request->post('helpdesk_w')->toInt());
            $config->helpdesk_sla_days = max(0, min(365, $request->post('helpdesk_sla_days')->toInt()));
            $config->helpdesk_mail_user = $request->post('helpdesk_mail_user')->textarea();
            $config->helpdesk_mail_agent = $request->post('helpdesk_mail_agent')->textarea();

            if (\Chat\Room\Model::ready() && $request->post('chat_enabled')->exists()) {
                $config->chat_enabled = $request->post('chat_enabled')->toInt() === 1 ? 1 : 0;
                $config->chat_greeting = mb_substr($request->post('chat_greeting')->textarea(), 0, 500);
            }
            if (\Chat\Ai\Model::ready() && $request->post('chat_ai')->exists()) {
                $config->chat_ai = $request->post('chat_ai')->toInt() === 1 ? 1 : 0;
                $config->chat_ai_daily = max(1, min(100000, $request->post('chat_ai_daily')->toInt()));
                $config->chat_ai_visitor = max(1, min(1000, $request->post('chat_ai_visitor')->toInt()));
            }

            if (!Config::save($config, ROOT_PATH.'settings/config.php')) {
                return $this->errorResponse(Language::replace('File %s cannot be created or is read-only.', 'settings/config.php'), 500);
            }

            \Index\Log\Model::add(0, 'helpdesk', 'Save', '{LNG_Module Settings} {LNG_Helpdesk}', $login->id);

            return $this->redirectResponse('reload', 'Saved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * POST api/helpdesk/settings/testinbox ลองเชื่อมต่อกล่องเมลด้วยค่าที่บันทึกไว้
     *
     * @param Request $request
     *
     * @return \Kotchasan\Http\Response
     */
    public function testinbox(Request $request)
    {
        try {
            ApiController::validateMethod($request, 'POST');
            $this->validateCsrfToken($request);

            $login = $this->authenticateRequest($request);
            if (!$login) {
                return $this->redirectResponse('/login', 'Unauthorized', 401);
            }
            if (!ApiController::canModify($login, ['can_config'])) {
                return $this->errorResponse('Permission required', 403);
            }
            if ((string) self::$cfg->helpdesk_inbox_host === '' || (string) self::$cfg->helpdesk_inbox_password === '') {
                return $this->errorResponse('Please fill in the mailbox settings and save first', 400);
            }
            list($error, $count) = \Helpdesk\Imap\Model::test();
            if ($error !== '') {
                return $this->errorResponse($error, 400);
            }

            return $this->successResponse([
                'actions' => [
                    [
                        'type' => 'notification',
                        'level' => 'success',
                        'message' => Language::replace('Connected to the mailbox, %s message(s) in the folder', $count)
                    ]
                ]
            ], 'Connected successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }

    /**
     * ค่าของ AI ในแชตสำหรับหน้าตั้งค่า คีย์ไม่อยู่ในนี้
     *
     * @return array
     */
    private static function chatAi()
    {
        $provider = \Chat\Ai\Model::provider();
        $usage = \Chat\Ai\Model::usage();
        $errors = [
            'network_error' => 'The AI service could not be reached or was too slow',
            'timeout' => 'The AI service could not be reached or was too slow',
            'provider_error' => 'The AI service had a problem',
            'auth_error' => 'The AI service refused the API key',
            'provider_quota' => 'The account at the AI service has no credit left',
            'rate_limit' => 'The AI service received too many requests',
            'not_found' => 'The AI service does not know this model',
            'length' => 'The AI answer was too long or not in the expected form',
            'format' => 'The AI answer was too long or not in the expected form'
        ];

        return [
            'chat_ai_ready' => \Chat\Ai\Model::ready() ? 1 : 0,
            'chat_ai' => (int) self::$cfg->chat_ai,
            'chat_ai_daily' => (int) self::$cfg->chat_ai_daily,
            'chat_ai_visitor' => (int) self::$cfg->chat_ai_visitor,
            'chat_ai_provider' => $provider['ready'] === 1 ? 1 : 0,
            'chat_ai_service' => $provider['ready'] === 1 ? $provider['text'].' ('.$provider['model'].')' : '',
            'chat_ai_usage' => Language::replace('Used today: %1 of %2. Last 30 days: %3 times, %4 tokens read and %5 tokens written.', [
                '%1' => number_format($usage['today']),
                '%2' => number_format((int) self::$cfg->chat_ai_daily),
                '%3' => number_format($usage['month']),
                '%4' => number_format($usage['input']),
                '%5' => number_format($usage['output'])
            ]),
            'chat_ai_error' => $usage['error'] === '' ? '' : Language::get($errors[$usage['error']] ?? 'The AI service had a problem')
        ];
    }

    /**
     * ค่าของกล่องเมลสำหรับหน้าตั้งค่า ไม่มีรหัสผ่าน มีเพียงบอกว่าตั้งไว้แล้วหรือยัง
     *
     * @return array
     */
    private static function inbox()
    {
        $file = \Helpdesk\Inbound\Model::lockFile();
        $lastRun = is_file($file) ? (int) filemtime($file) : 0;
        $cron = ROOT_PATH.'modules/helpdesk/cron.php';
        $hasPassword = (string) self::$cfg->helpdesk_inbox_password !== '';

        return [
            'inbox_ready' => \Helpdesk\Inbound\Model::ready() ? 1 : 0,
            'helpdesk_inbox' => empty(self::$cfg->helpdesk_inbox) ? 0 : 1,
            'helpdesk_inbox_new' => (int) self::$cfg->helpdesk_inbox_new,
            'helpdesk_inbox_address' => (string) self::$cfg->helpdesk_inbox_address,
            'helpdesk_inbox_host' => (string) self::$cfg->helpdesk_inbox_host,
            'helpdesk_inbox_port' => (int) self::$cfg->helpdesk_inbox_port,
            'helpdesk_inbox_security' => (string) self::$cfg->helpdesk_inbox_security,
            'helpdesk_inbox_username' => (string) self::$cfg->helpdesk_inbox_username,
            'helpdesk_inbox_password_placeholder' => $hasPassword ? '••••••••' : '',
            'helpdesk_inbox_folder' => (string) self::$cfg->helpdesk_inbox_folder,
            'inbox_cron' => '*/5 * * * * php '.(preg_match('#^[A-Za-z0-9_./-]+$#', $cron) ? $cron : escapeshellarg($cron)),
            'inbox_last_run' => $lastRun > 0 ? date('Y-m-d H:i:s', $lastRun) : '',
            'inbox_error' => $lastRun > 0 ? (string) file_get_contents($file, false, null, 0, 500) : '',
            'inbox_mails' => \Helpdesk\Inbound\Model::recent()
        ];
    }

    /**
     * ตรวจและใส่ค่าของกล่องเมลลงใน $config
     *
     * @param Request $request
     * @param object $config
     *
     * @return array ข้อผิดพลาด
     */
    private static function saveInbox(Request $request, $config)
    {
        $errors = [];
        $enabled = $request->post('helpdesk_inbox')->toInt() === 1;
        $host = strtolower(trim($request->post('helpdesk_inbox_host')->toString()));
        $port = $request->post('helpdesk_inbox_port')->toInt();
        $username = (string) preg_replace('/[\x00-\x1f\x7f]+/', '', trim($request->post('helpdesk_inbox_username')->toString()));
        $address = trim($request->post('helpdesk_inbox_address')->toString());
        $password = \Kotchasan\Text::password($request->post('helpdesk_inbox_password')->toString());
        $stored = (string) ($config->helpdesk_inbox_password ?? '');

        if ($host !== '' && !preg_match('/^[a-z0-9.:-]+$/', $host)) {
            $errors['helpdesk_inbox_host'] = 'Invalid data';
        }
        if ($address !== '' && !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $errors['helpdesk_inbox_address'] = 'Invalid data';
        }
        if ($port < 1 || $port > 65535) {
            $errors['helpdesk_inbox_port'] = 'Invalid data';
        }
        // รหัสผ่านที่เก็บไว้เป็นของเซิร์ฟเวอร์และผู้ใช้เดิม ห้ามส่งไปที่อื่น
        $changed = $host !== (string) ($config->helpdesk_inbox_host ?? '')
            || $port !== (int) ($config->helpdesk_inbox_port ?? 993)
            || $username !== (string) ($config->helpdesk_inbox_username ?? '');
        if ($password === '' && $stored !== '' && $changed && $host !== '') {
            $errors['helpdesk_inbox_password'] = 'Please re-enter the password when changing the mail server';
        }
        if ($enabled) {
            foreach (['helpdesk_inbox_host' => $host, 'helpdesk_inbox_username' => $username, 'helpdesk_inbox_address' => $address, 'helpdesk_inbox_password' => $password.$stored] as $key => $value) {
                if ($value === '' && !isset($errors[$key])) {
                    $errors[$key] = 'Please fill in';
                }
            }
            if (\Gcms\Api::normalizeSiteUrl($config->web_url ?? '') === '') {
                // งานตั้งเวลาไม่รู้ที่อยู่ของเว็บ
                $errors['helpdesk_inbox'] = 'Please set the Website URL in the general settings first';
            } elseif (!filter_var((string) ($config->noreply_email ?? ''), FILTER_VALIDATE_EMAIL)) {
                $errors['helpdesk_inbox'] = 'Please set up outgoing email in the email settings first';
            } elseif ((string) (self::$cfg->password_key ?? '') === '') {
                $errors['helpdesk_inbox'] = 'password_key is missing in settings/config.php';
            }
        }
        if (!empty($errors)) {
            return $errors;
        }

        $config->helpdesk_inbox = $enabled ? 1 : 0;
        $config->helpdesk_inbox_new = max(0, min(2, $request->post('helpdesk_inbox_new')->toInt()));
        $config->helpdesk_inbox_address = $address;
        $config->helpdesk_inbox_host = $host;
        $config->helpdesk_inbox_port = $port;
        $config->helpdesk_inbox_security = $request->post('helpdesk_inbox_security')->toString() === 'tls' ? 'tls' : 'ssl';
        $config->helpdesk_inbox_username = $username;
        $config->helpdesk_inbox_password = $host === '' ? '' : ($password === '' ? $stored : $password);
        $folder = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $request->post('helpdesk_inbox_folder')->toString()));
        $config->helpdesk_inbox_folder = $folder === '' ? 'INBOX' : $folder;

        return [];
    }
}
