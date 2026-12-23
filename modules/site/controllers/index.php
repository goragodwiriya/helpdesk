<?php
/**
 * @filesource modules/site/controllers/index.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Site\Index;

use Gcms\Api as ApiController;
use Kotchasan\Http\Request;

/**
 * GET api/site/index/get  หน้าตาของหน้าเว็บฝั่งลูกค้า เปิดได้โดยไม่ต้องเข้าระบบ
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

            return $this->successResponse(\Site\Settings\Model::publicData(), 'Data retrieved successfully');
        } catch (\Exception $e) {
            return $this->errorResponse(self::exceptionMessage($e), $e->getCode() ?: 500, $e);
        }
    }
}
