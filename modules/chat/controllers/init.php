<?php
/**
 * @filesource modules/chat/controllers/init.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Init;

use Chat\Room\Model as Room;

/**
 * เมนูของแชต
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Controller extends \Gcms\Controller
{
    /**
     * @param array $menus
     * @param mixed $params
     * @param object|null $login
     *
     * @return array
     */
    public static function initMenus($menus, $params = null, $login = null)
    {
        if (!Room::enabled() || !Room::isStaff($login)) {
            return $menus;
        }

        return parent::insertMenuAfter($menus, [
            [
                'title' => '{LNG_Chat}',
                'icon' => 'icon-comments',
                'url' => '/chat-desk'
            ]
        ], 'dashboard');
    }
}
