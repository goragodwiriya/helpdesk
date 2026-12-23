<?php
/**
 * @filesource modules/knowledge/controllers/init.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Init;

use Knowledge\Article\Model as Article;

/**
 * เมนูของคลังความรู้ ใช้สิทธิ์เดียวกับศูนย์ช่วยเหลือ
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
        if (!$login || !Article::ready()) {
            return $menus;
        }
        $menu = [
            'title' => '{LNG_Knowledge base}',
            'icon' => 'icon-book',
            'url' => '/knowledge'
        ];
        if (Article::isStaff($login)) {
            unset($menu['url']);
            $menu['children'] = [
                ['title' => '{LNG_Read articles}', 'url' => '/knowledge', 'icon' => 'icon-search'],
                ['title' => '{LNG_Manage articles}', 'url' => '/knowledge-articles', 'icon' => 'icon-edit']
            ];
            if (Article::canPublish($login)) {
                $menu['children'][] = ['title' => '{LNG_Import articles}', 'url' => '/knowledge-import', 'icon' => 'icon-import'];
            }
        }

        return parent::insertMenuAfter($menus, [$menu], 'dashboard');
    }
}
