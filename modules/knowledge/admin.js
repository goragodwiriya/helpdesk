/**
 * modules/knowledge/admin.js
 *
 * หน้าและส่วนเสริมของโมดูลคลังความรู้
 */
EventManager.on('router:initialized', () => {
  // หน้าอ่าน เปิดได้โดยไม่ต้องเข้าระบบ
  RouterManager.register('/knowledge', {
    template: 'knowledge/index.html',
    title: '{LNG_Knowledge base}',
    requireAuth: false,
    layout: 'layouts/site.html'
  });

  RouterManager.register('/knowledge-article', {
    template: 'knowledge/article.html',
    title: '{LNG_Knowledge base}',
    requireAuth: false,
    layout: 'layouts/site.html'
  });

  RouterManager.register('/knowledge-articles', {
    template: 'knowledge/articles.html',
    title: '{LNG_Manage articles}',
    requireAuth: true
  });

  RouterManager.register('/knowledge-write', {
    template: 'knowledge/write.html',
    title: '{LNG_Write an article}',
    menuPath: '/knowledge-articles',
    requireAuth: true
  });

  RouterManager.register('/knowledge-import', {
    template: 'knowledge/import.html',
    title: '{LNG_Import articles}',
    requireAuth: true
  });
});

/**
 * ช่องค้นหาของหน้าอ่าน คำค้นอยู่ใน URL จึงส่งลิงก์ผลการค้นหาต่อได้
 */
document.addEventListener('submit', (event) => {
  const form = event.target.closest?.('form[data-knowledge-search]');
  if (!form) {
    return;
  }
  event.preventDefault();
  const q = form.querySelector('[name=q]').value.trim();
  RouterManager.navigate('/knowledge' + (q === '' ? '' : '?q=' + encodeURIComponent(q)));
});

/**
 * บทความนี้ช่วยได้หรือไม่
 */
document.addEventListener('click', async (event) => {
  const button = event.target.closest?.('[data-knowledge-vote]');
  if (!button) {
    return;
  }
  const box = button.closest('.knowledge-vote');
  box.querySelectorAll('button').forEach((item) => {
    item.disabled = true;
  });
  try {
    const helpful = button.dataset.knowledgeVote === '1';
    await ApiService.post('api/knowledge/index/vote', {id: box.dataset.id, helpful: helpful ? 1 : 0});
    box.classList.add(helpful ? 'is-helpful' : 'is-unhelpful');
  } catch (error) {
    box.querySelectorAll('button').forEach((item) => {
      item.disabled = false;
    });
    NotificationManager.error(Now.translate('Unable to complete the transaction'));
  }
});

/**
 * ชื่อบทความเป็นชื่อของแท็บ บทความกับชื่อหน้าของ RouterManager มาถึงก่อนหลังไม่แน่นอน จึงตั้งจากทั้งสองเหตุการณ์
 */
function setKnowledgeTitle() {
  const title = document.querySelector('.knowledge-article h1');
  if (title?.textContent) {
    document.title = title.textContent;
  }
}
EventManager.on('api:content-rendered', setKnowledgeTitle);
EventManager.on('route:changed', () => window.setTimeout(setKnowledgeTitle, 0));

/**
 * แบบฟอร์มเปิด Ticket: แสดงบทความที่เกี่ยวข้องระหว่างพิมพ์หัวเรื่อง
 * <div data-knowledge-suggest="id ของช่องหัวเรื่อง" hidden></div>
 */
let knowledgeSuggestTimer = 0;
document.addEventListener('input', (event) => {
  const box = event.target.id && document.querySelector('[data-knowledge-suggest="' + CSS.escape(event.target.id) + '"]');
  if (!box) {
    return;
  }
  window.clearTimeout(knowledgeSuggestTimer);
  knowledgeSuggestTimer = window.setTimeout(async () => {
    const q = event.target.value.trim();
    let items = [];
    if (q.length >= 4) {
      try {
        const response = await ApiService.get('api/knowledge/index/suggest', {q});
        items = response?.data?.data?.items || response?.data?.items || [];
      } catch (error) {
        items = [];
      }
    }
    if (q !== event.target.value.trim()) {
      return;
    }
    const list = box.querySelector('ul');
    list.replaceChildren(...items.map((item) => {
      const link = document.createElement('a');
      link.href = 'knowledge-article?id=' + item.id;
      link.target = '_blank';
      link.rel = 'noopener';
      link.textContent = item.topic;
      const li = document.createElement('li');
      li.appendChild(link);
      return li;
    }));
    box.hidden = items.length === 0;
  }, 500);
});

/**
 * ตัวแก้ไขข้อความของหน้าเขียนบทความ โหลดเฉพาะหน้านี้
 *
 * @param {HTMLElement} element
 */
function initKnowledgeWrite(element) {
  const textarea = element.querySelector('#knowledge_detail');
  let editor = null;
  let closed = false;
  Utils.dom.loadResources(['Now/dist/richtext-editor.min.css', 'Now/dist/richtext-editor.min.js']).then(() => {
    if (closed || !textarea || !window.RichTextEditor) {
      return;
    }
    const upload = {uploadUrl: 'api/knowledge/write/upload', fileBrowser: {enabled: false}};
    editor = window.RichTextEditor.create(textarea, {
      minHeight: 360,
      stickyToolbar: true,
      plugins: ['link', 'image', 'table', 'video', 'pasteCleaner', 'fullscreen'],
      toolbar: [
        ['heading', 'bold', 'italic', 'underline'],
        ['bulletList', 'numberedList', 'blockquote', 'codeBlock'],
        ['alignLeft', 'alignCenter'],
        ['link', 'image', 'video', 'table'],
        ['textColor', 'backgroundColor'],
        ['undo', 'redo', 'removeFormat', 'fullscreen']
      ],
      image: upload,
      link: {uploadUrl: null, fileBrowser: {enabled: false}}
    });
  }).catch((error) => console.error('RichTextEditor failed to load:', error));

  return () => {
    closed = true;
    editor?.destroy();
  };
}

/**
 * คอลัมน์ชื่อบทความในตารางจัดการ
 *
 * @param {HTMLElement} cell
 * @param {string} rawValue
 * @param {Object} row
 */
function formatKnowledgeTopic(cell, rawValue, row) {
  const link = document.createElement('a');
  link.href = '/knowledge-article?id=' + row.id;
  link.textContent = rawValue || '';
  const meta = document.createElement('small');
  meta.className = 'knowledge-table-meta';
  meta.textContent = [row.category_topic, row.writer].filter(Boolean).join(' · ');
  cell.replaceChildren(link, meta);
}

/**
 * คอลัมน์สถานะของบทความ
 *
 * @param {HTMLElement} cell
 * @param {string} rawValue
 * @param {Object} row
 */
function formatKnowledgeStatus(cell, rawValue, row) {
  const mark = document.createElement('span');
  mark.className = 'knowledge-status is-status' + Number(row.status);
  mark.textContent = row.status_text || '';
  cell.replaceChildren(mark);
}
