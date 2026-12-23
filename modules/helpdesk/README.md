# โมดูล helpdesk (ศูนย์ช่วยเหลือ)

พอร์ตจาก `/mnt/Server/htdocs/now.js/helpdesk/helpdesk/modules/helpdesk`
(Kotchasan 6.x render ฝั่ง server, DataTable + View classes, 3,708 บรรทัด)
มาเป็นโมดูล pluggable ของ Now.js — ทำงานเหมือนเดิมครบทุกฟีเจอร์ และใช้ข้อมูลเดิมได้ทันที

ตรวจด้วย `php modules/helpdesk/tests/run.php` — 369 assertion แบบ end-to-end
ชุดทดสอบสร้างฐานข้อมูลของตัวเองจากสคีมาและข้อมูลของระบบเดิม รัน `install/upgrade2.php` ของจริง
แล้วจึงเรียก Controller ทั้งหมด จบแล้วลบฐานทดสอบทิ้ง (ไม่แตะฐานข้อมูลจริง)

## แผนที่ระบบเดิม → ระบบใหม่

| เดิม (`module=`) | route | API | ชนิด |
|---|---|---|---|
| `Home\Controller::addBlock` | `/` | `api/helpdesk/dashboard/get` · `/graph` | `\Gcms\Api` + `data-component="api"` |
| `helpdesk-history` | `/helpdesk` | `api/helpdesk/tickets` | `\Gcms\Table` |
| `helpdesk-setup` | `/helpdesk-jobs` | `api/helpdesk/jobs` + `/action` + `/export` | `\Gcms\Table` |
| `helpdesk-receive` | `/helpdesk-receive?id=` | `api/helpdesk/receive/get\|save\|removefile` | `\Gcms\Api` + `data-form` |
| `helpdesk-detail` | `/helpdesk-detail?id=` | `api/helpdesk/detail/get\|reply\|action\|removefile` | `\Gcms\Api` + `data-form` |
| `helpdesk-settings` | `/helpdesk-settings` | `api/helpdesk/settings/get\|save` | `\Gcms\Api` |
| `helpdesk-categories&type=` `helpdesk-statuses&type=` | `/helpdesk-categories?type=` | `api/helpdesk/categories/get\|save` | `\Gcms\Api` + `data-editable-rows` |

ระบบเดิมแยกหน้าหมวดหมู่กับหน้าสถานะเป็นสองชุดคนละแบบ (ตารางแก้รวด กับ ตาราง+modal)
ทั้งที่เก็บใน `category` ตารางเดียวกัน จึงรวมเป็นชุดเดียว 3 เมนูแยกด้วย `?type=`

## ฐานข้อมูล

| ตาราง | หมายเหตุ |
|---|---|
| `{prefix}_helpdesk` | Ticket · เดิม `create_date` → `created_at` · เพิ่ม `agent_id` `updated_at` `due_date` · `detail` เป็น TEXT |
| `{prefix}_helpdesk_status` | ข้อความตอบกลับ แถวแรกของแต่ละ Ticket คือเนื้อหาที่ผู้แจ้งเปิดเรื่องไว้ · `comment` เป็น TEXT |
| `{prefix}_helpdesk_mail` | อีเมลที่ระบบอ่านจากกล่องเมลแล้ว และผลของแต่ละฉบับ กันการรับซ้ำ |
| `{prefix}_category` | `ticketstatus` `ticketpriority` `category` · `published` → `is_active` (base จัดการให้) |
| `{prefix}_number` | running number ของ `ticket_no` · เดิม `last_update` → `updated_at` และตัดคอลัมน์ `key` |

ไฟล์แนบอยู่ที่ `datas/helpdesk-<รหัส>/<helpdesk_status.id>/` เปิดผ่าน `modules/download/download.php`
ไฟล์ในโฟลเดอร์เดิม `datas/helpdesk/` ถูกย้ายให้เองครั้งแรกที่มีคนเข้าระบบ (ดู `models/attachment.php`)

## ปุ่มในอีเมลของผู้แจ้ง

อีเมลแจ้งคำตอบของเจ้าหน้าที่มีปุ่ม "แก้ได้แล้ว" (ปิดงาน) และ "ยังไม่หาย" (เปลี่ยนเป็นสถานะเปิดใหม่)
ปุ่มเปิดหน้า `/helpdesk-answer` ซึ่งต้องกดยืนยันอีกครั้ง เปิดลิงก์อย่างเดียวไม่เปลี่ยนอะไร
ลิงก์ใช้ได้ 14 วัน เฉพาะ Ticket และผู้แจ้งคนนั้น และเฉพาะกับคำตอบล่าสุดของเจ้าหน้าที่ (ดู `models/answer.php`)
ที่อยู่เว็บในลิงก์มาจาก `web_url` ในหน้าตั้งค่าทั่วไป ถ้าไม่ได้ตั้งไว้ใช้ที่อยู่ที่กำลังเปิดอยู่

## รับอีเมลตอบกลับ

ปิดอยู่จนกว่าจะเปิดในหน้าตั้งค่าโมดูล (`/helpdesk-settings`) อ่านกล่องเมลด้วย IMAP ผ่าน `cron.php`
(`models/imap.php` ใช้เพียง openssl ไม่ต้องมี ext-imap) บรรทัดของ cron อยู่ในหน้าเดียวกัน พร้อมปุ่มทดสอบ

| ไฟล์ | หน้าที่ |
|---|---|
| `cron.php` | ทำงานทีละรอบ เรียกผ่านเว็บไม่ได้ |
| `models/imap.php` | อ่านกล่องเมล ตรวจใบรับรองของเซิร์ฟเวอร์เสมอ |
| `models/mime.php` | แยกข้อความและไฟล์แนบ แปลงเป็น UTF-8 (รวม TIS-620) |
| `models/inbound.php` | จับคู่กับ Ticket ตรวจผู้ส่ง จำกัดจำนวน บันทึก |

- การตอบกลับต้องมีรหัสอ้างอิงที่ลงลายเซ็นไว้ และส่งจากที่อยู่ของผู้แจ้งคนนั้น ตอบ Ticket ที่ปิดแล้วเป็นการเปิดใหม่
- การเปิด Ticket ใหม่ทางอีเมล (`helpdesk_inbox_new`) 0 = ไม่ได้ (ค่าเริ่มต้น) 1 = สมาชิก 2 = ทุกคน
- ผู้ที่ไม่ใช่สมาชิกไม่มีบัญชี `customer_id` เป็น 0 ชื่อและอีเมลอยู่ใน `guest_name` `guest_email` ได้คำตอบและไฟล์ทางอีเมล
- ตอบอัตโนมัติ จดหมายข่าว และอีเมลของระบบเองถูกข้าม ที่ไม่ได้รับยังอยู่ในกล่องเมลเป็นยังไม่ได้อ่าน
- จำกัด: อีเมล 15 MB ไฟล์แนบ 10 ไฟล์ · ตอบกลับ 10 ครั้งต่อ Ticket ต่อชั่วโมง · Ticket ใหม่ต่อวัน สมาชิก 10 ที่อยู่อื่น 5 รวมผู้ที่ไม่ใช่สมาชิก 50

**สิทธิ์ใช้ชื่อเดิม** `can_manage_helpdesk` และ `helpdesk_agent` ผู้ใช้เดิมไม่ต้องตั้งค่าใหม่

## ค่ากำหนด (`settings/config.php`)

`helpdesk_first_status` `helpdesk_closed_status` `helpdesk_reopened_status`
`helpdesk_prefix` `helpdesk_no` `helpdesk_w` `helpdesk_img_typies`
`helpdesk_sla_days` `helpdesk_mail_user` `helpdesk_mail_agent`
`helpdesk_inbox` `helpdesk_inbox_new` `helpdesk_inbox_address` `helpdesk_inbox_host` `helpdesk_inbox_port`
`helpdesk_inbox_security` `helpdesk_inbox_username` `helpdesk_inbox_password` `helpdesk_inbox_folder`

ประกาศไว้ 3 ที่ตามกฎ: `Gcms/Config.php` · `install/settings/config.php` · `install/upgrade2.php`

## บั๊กของระบบเดิมที่แก้ไปพร้อมกัน

1. `models/receive.php` — `Model::get($id)` ตอนแก้ไขลืม `->first()` คืน QueryBuilder ทำให้ "แก้ไข Ticket" กลายเป็นสร้างใหม่
2. `models/settings.php` — ฟอร์มมีช่อง "สถานะเมื่อเปิดใหม่" แต่ `submit()` ไม่บันทึก `helpdesk_reopened_status`
3. `models/detail.php` — ลบ reply ได้โดยไม่ตรวจว่าอยู่ใน Ticket ไหน และไม่ตรวจความเป็นเจ้าของ
4. `models/setup.php` — `reopen` ไม่ตรวจว่า Ticket ปิดอยู่จริงหรือไม่
5. `models/statuses.php` vs `controllers/statuses.php` — หน้าเพจเช็ค `can_manage_helpdesk` แต่ action เช็ค `can_config`
6. `views/detail.php` — ปุ่ม Reopen แสดงให้ผู้แจ้งเห็น แต่ endpoint ต้องมีสิทธิ์ Agent ผู้แจ้งกดแล้วไม่ทำงาน
7. `models/statuses.php` — `all()`/`toSelect()` อ้างคอลัมน์ `status_id` ที่ไม่มีในตาราง `category`
8. `views/setup.php` `views/history.php` — `$img` อาจไม่ถูกกำหนดถ้าชื่อผู้แจ้งว่าง
9. `models/categories.php` — บันทึกหมวดหมู่แบบ DELETE แล้ว INSERT ทำให้ `color`/`published` ถูกรีเซ็ต

## ฟีเจอร์ที่เพิ่มจากระบบเดิม

- `agent_id` เป็นเจ้าของงานจริง (เดิมอนุมานจากการตอบ ทำให้ต้อง JOIN + GROUP_CONCAT ทุก query)
  พร้อมปุ่ม "รับงาน" และการมอบหมายจากหน้ารายละเอียด
- `updated_at` แทนการคำนวณ `MAX(created_at)` ของตารางข้อความทุกครั้ง
- `due_date` (SLA) + ไฮไลต์งานเกินกำหนด + ตัวกรอง `overdue`
- ผู้แจ้งเปิด Ticket ของตัวเองใหม่ได้ (แก้บั๊กข้อ 6)
- Export CSV ของรายการ Ticket
- Dashboard หน้าแรก + กราฟ Ticket รายเดือน
- ค้นหาจากชื่อผู้แจ้งได้ในหน้าเจ้าหน้าที่
- อีเมลแจ้งเตือนเป็น HTML (`views/email.html`) ข้อความเกริ่นนำแก้ไขได้จากหน้าตั้งค่า
- แสดงจำนวนไฟล์แนบในรายการ Ticket

## ข้อควรรู้

- `Gcms\EmailTemplate` ของ base ยังใช้ไม่ได้ — อ้างตาราง `emailtemplate` ที่ไม่มีในตัวติดตั้ง
  และ `modules/index/models/email.php` เรียก `EmailTemplate::register()` กับ `send()` 4 พารามิเตอร์
  ซึ่งไม่มีจริงในคลาส โมดูลนี้จึงเรนเดอร์อีเมลเองจาก `views/email.html`
- `\Kotchasan\Model` มีเมธอด `insert/update/delete/select` แบบ non-static
  ห้ามตั้งชื่อเมธอด static ในโมเดลซ้ำกับชื่อเหล่านี้ (PHP fatal ทันที)
- `QueryBuilder::join()` รับ `(table, condition, type)` ไม่ใช่ `(table, type, condition)` แบบ Kotchasan รุ่นเก่า
