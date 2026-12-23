/**
 * modules/site/admin.js
 *
 * หน้าเว็บฝั่งลูกค้า: ผู้เยี่ยมชมและสมาชิกทั่วไปใช้ layouts/site.html เจ้าหน้าที่ใช้หลังบ้านเดิม
 * ที่อยู่ของทุกหน้าเหมือนเดิม ลิงก์ในอีเมลเก่าจึงยังใช้ได้
 *
 * layout เลือกจากสิทธิ์เพื่อการแสดงผลเท่านั้น API ของแต่ละหน้าตรวจสิทธิ์เองเสมอ
 */
const CustomerSite = {
  LAYOUT: 'layouts/site.html',
  // หน้าที่ลูกค้าและเจ้าหน้าที่ใช้ร่วมกัน เปลี่ยน layout ตามผู้ใช้
  SHARED: ['/helpdesk', '/helpdesk-receive', '/helpdesk-detail', '/profile', '/403', '/404'],

  config: null,
  loading: null,
  // ค่าที่ยังไม่บันทึกจากหน้าตั้งค่า (หน้านี้เปิดอยู่ใน iframe ของหน้านั้น)
  preview: null,

  user() {
    const auth = Now.getManager('auth');
    return auth?.isAuthenticated() ? auth.getUser() : null;
  },

  /**
   * ผู้ดูแลและผู้ที่มีสิทธิ์อย่างน้อยหนึ่งอย่างใช้หลังบ้าน
   */
  isStaff() {
    const user = this.user();
    if (!user) {
      return false;
    }
    const permission = Array.isArray(user.permission) ? user.permission.join('') : String(user.permission || '');
    return Number(user.status) === 1 || permission.replace(/[\s,]/g, '') !== '';
  },

  role() {
    if (this.preview || !this.user()) {
      return 'guest';
    }
    return this.isStaff() ? 'staff' : 'customer';
  },

  routes() {
    const backOffice = RouterManager.config.layout;
    const byRole = (route, values) => Object.entries(values).forEach(([key, [customer, staff]]) => {
      Object.defineProperty(route, key, {configurable: true, enumerable: true, get: () => this.isStaff() ? staff : customer});
    });

    // หน้าแรก: เจ้าหน้าที่เห็นสรุป Ticket คนอื่นเห็นคลังความรู้
    RouterManager.register('/', {template: 'helpdesk/dashboard.html', title: '{LNG_Helpdesk}', requireAuth: false});
    byRole(RouterManager.routes.get('/'), {
      template: ['knowledge/index.html', 'helpdesk/dashboard.html'],
      layout: [this.LAYOUT, backOffice]
    });
    this.SHARED.forEach((path) => {
      const route = RouterManager.routes.get(path);
      if (route) {
        byRole(route, {layout: [this.LAYOUT, backOffice]});
      }
    });
    byRole(RouterManager.config.notFound, {layout: [this.LAYOUT, backOffice]});

    RouterManager.register('/site-settings', {
      template: 'settings/site.html',
      title: '{LNG_Customer Pages}',
      requireAuth: true
    });
  },

  /**
   * หน้าตาที่ตั้งไว้ อ่านครั้งเดียวต่อการเปิดเว็บ อ่านไม่ได้ใช้ค่าเริ่มต้น
   */
  load() {
    this.loading = this.loading || ApiService.get('api/site/index/get', {}, {cache: {enabled: false}}).then((response) => {
      this.config = response?.data?.data || {};
    }).catch(() => {
      this.config = {};
    });
    return this.loading;
  },

  async update(path, query) {
    const site = document.querySelector('[data-site]');
    if (!site) {
      document.body.classList.remove('site-body');
      return;
    }
    if (path !== undefined) {
      this.path = path;
      this.query = query || {};
    }
    if (!this.preview) {
      await this.load();
    }
    const config = this.preview || this.config;
    const role = this.role();
    const user = this.user();
    const base = RouterManager.config.base || '/';
    const all = (name) => site.querySelectorAll('[data-site-' + name + ']');
    const text = (name, value) => all(name).forEach((item) => {
      item.textContent = value;
    });
    const t = (key) => Now.translate(key);

    // แบบ ส่วนที่แสดง และชนิดของหน้า
    const reading = ['/', '/knowledge', '/knowledge-article'].includes(this.path);
    const home = ['/', '/knowledge'].includes(this.path) && !this.query.q && !this.query.category && !(Number(this.query.page) > 1);
    site.className = 'site look-' + (config.look === 'b' ? 'b' : 'a') + (home ? ' is-home' : reading ? ' is-reading' : ' is-page');
    ['categories', 'popular', 'help'].forEach((name) => {
      site.classList.toggle('no-' + name, Number(config[name] ?? 1) !== 1);
    });
    site.classList.toggle('is-preview', !!this.preview);
    site.classList.toggle('no-chat', Number(config.chat ?? 0) !== 1);
    site.classList.toggle('has-image', !!config.image);
    document.body.classList.add('site-body');
    this.colors(document.body, config.color);

    // ข้อความ
    text('name', config.name || '');
    text('heading', config.heading || t('How can we help you?'));
    text('text', config.text || t('Search for an answer now, or send your problem to our staff'));
    text('contact', config.contact || '');
    const q = site.querySelector('.site-search input');
    if (document.activeElement !== q) {
      q.value = this.query.q || '';
    }
    if (home && config.name && !this.preview) {
      document.title = config.name;
    }

    // รูป
    all('logo').forEach((item) => {
      item.classList.toggle('icon-support', !config.logo);
      item.style.backgroundImage = config.logo ? 'url("' + encodeURI(decodeURI(config.logo)) + '")' : '';
    });
    all('image').forEach((item) => {
      item.hidden = !config.image;
      if (config.image) {
        item.src = config.image;
      } else {
        item.removeAttribute('src');
      }
    });
    all('drawing').forEach((item) => {
      item.toggleAttribute('hidden', !!config.image);
    });
    site.style.setProperty('--site-image', config.image ? 'url("' + encodeURI(decodeURI(config.image)) + '")' : 'none');

    // เมนู
    const links = [{text: t('Knowledge base'), url: '/knowledge', active: reading, name: 'site-links-home'}];
    if (role === 'customer') {
      links.push({text: t('My tickets'), url: '/helpdesk', active: ['/helpdesk', '/helpdesk-detail'].includes(this.path)});
      // จอแคบไม่มีที่ให้ปุ่มในแถบบน
      links.push({text: t('Create ticket'), url: '/helpdesk-receive?id=0', active: this.path === '/helpdesk-receive', name: 'site-links-new'});
    }
    links.push(...(config.links || []));
    site.querySelector('[data-site-links]').replaceChildren(...links.map((item) => {
      const link = document.createElement('a');
      link.textContent = item.text;
      if (/^https?:\/\//i.test(item.url)) {
        link.href = item.url;
        link.target = '_blank';
        link.rel = 'noopener';
      } else if (/^\/(?!\/)/.test(item.url)) {
        link.href = item.url;
      }
      if (item.active) {
        link.setAttribute('aria-current', 'page');
      }
      link.className = item.name || '';
      return link;
    }));
    all('home').forEach((item) => {
      item.setAttribute('href', role === 'staff' || this.preview ? '/knowledge' : '/');
    });
    all('show').forEach((item) => {
      item.hidden = !item.dataset.siteShow.split(' ').includes(role);
    });
    if (role !== 'guest') {
      text('user', user.name || user.username || '');
      all('avatar').forEach((item) => {
        item.src = user.avatar || base + 'images/default-avatar.webp';
      });
      all('profile').forEach((item) => {
        item.setAttribute('href', '/profile?id=' + Number(user.id));
      });
    }
    all('user').forEach((item) => item.closest('details')?.removeAttribute('open'));
    site.classList.add('is-ready');
  },

  /**
   * สีที่ตั้งเองอาจอ่อนหรือเข้มเท่าใดก็ได้ จึงคำนวณสีตัวอักษรบนสีนั้น
   * และสีของลิงก์กับปุ่มที่อ่านออกบนพื้นขาว (อัตราส่วนไม่ต่ำกว่า 4.5)
   */
  colors(element, color) {
    const hex = /^#[0-9a-f]{6}$/i.test(color || '') ? color : '#4361ee';
    const rgb = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
    const light = (values) => {
      const [r, g, b] = values.map((v) => v / 255 <= 0.03928 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4);
      return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    const onWhite = (values) => 1.05 / (light(values) + 0.05);
    const css = (values) => 'rgb(' + values.map(Math.round).join(',') + ')';
    let link = rgb;
    while (onWhite(link) < 4.5) {
      link = link.map((v) => v * 0.94);
    }
    const values = {
      '--site-color': hex,
      '--site-on': onWhite(rgb) >= 4 ? '#fff' : '#1b2130',
      '--color-primary': css(link),
      '--color-primary-hover': css(link.map((v) => v * 0.85))
    };
    Object.entries(values).forEach(([name, value]) => element.style.setProperty(name, value));
  }
};
window.CustomerSite = CustomerSite;

EventManager.on('router:initialized', () => CustomerSite.routes());
EventManager.on('route:changed', (event) => {
  const data = event?.data || event || {};
  CustomerSite.update(data.path || window.location.pathname, Object.fromEntries(new URLSearchParams(window.location.search)));
});
// กดลิงก์ไปหน้าที่ต้องเข้าระบบ (เช่น เปิด Ticket): เข้าระบบแล้วไปหน้านั้นต่อ
// RouterManager จำหน้าที่กดลิงก์มา ไม่ใช่หน้าที่จะไป
EventManager.on('route:guard:rejected', (event) => {
  const {reason, originalPath} = event?.data || event || {};
  const base = (RouterManager.config.base || '/').replace(/\/$/, '');
  if (reason !== 'authentication_required' || !/^\/(?!\/)/.test(originalPath || '') || base + originalPath === window.location.pathname) {
    return;
  }
  try {
    sessionStorage.setItem('auth_intended_route', JSON.stringify({path: base + originalPath, query: '', hash: '', timestamp: Date.now()}));
  } catch (error) {
    // ใช้ sessionStorage ไม่ได้ เข้าระบบแล้วไปหน้าแรกตามเดิม
  }
});
// เปลี่ยนภาษาหรือบันทึกข้อมูลส่วนตัวแล้ว ข้อความที่เติมเองต้องเปลี่ยนตาม
EventManager.on('locale:changed', () => CustomerSite.update());

/**
 * หน้าตั้งค่า "หน้าเว็บลูกค้า": ตัวอย่างคือหน้าเว็บจริงใน iframe ที่ได้ค่าจากฟอร์มก่อนบันทึก
 *
 * @param {HTMLElement} element
 * @param {Object} data
 */
function initSiteSettings(element, data) {
  const page = element.closest('.site-settings') || element;
  const frame = page.querySelector('iframe');
  const stage = page.querySelector('.site-settings-stage');
  const saved = data?.data?.data || data?.data || data || {};
  const urls = {};
  let timer = 0;
  let closed = false;
  const value = (name) => element.elements[name]?.value?.trim() || '';
  const checked = (name) => element.elements[name]?.checked ? 1 : 0;

  const picture = (name) => {
    const file = element.querySelector('input[type=file]#' + name)?.files?.[0];
    if (urls[name] && urls[name].file !== file) {
      URL.revokeObjectURL(urls[name].url);
      delete urls[name];
    }
    if (file) {
      urls[name] = urls[name] || {file, url: URL.createObjectURL(file)};
      return urls[name].url;
    }
    const url = saved[name]?.[0]?.url || '';
    return url.includes('images/no-image') ? '' : url;
  };
  const draft = () => ({
    look: element.querySelector('[name=site_look]:checked')?.value || 'a',
    color: value('site_color'),
    name: value('site_name') || saved.web_title || '',
    heading: value('site_heading'),
    text: value('site_text'),
    contact: value('site_contact'),
    categories: checked('site_categories'),
    popular: checked('site_popular'),
    help: checked('site_help'),
    chat: checked('chat_enabled'),
    logo: picture('site_logo') || saved.default_logo || '',
    image: picture('site_image'),
    links: [1, 2, 3, 4].map((i) => ({text: value('site_link_text' + i), url: value('site_link_url' + i)})).filter((item) => item.text !== '')
  });
  const show = () => {
    const site = frame.contentWindow?.CustomerSite;
    if (closed) {
      return;
    }
    if (!site) {
      timer = window.setTimeout(show, 200);
      return;
    }
    site.preview = draft();
    site.update();
  };
  // หน้าจอคอมย่อให้พอดีช่อง ตัวอย่างจึงเป็นหน้าแบบเดียวกับที่ลูกค้าเห็นบนคอม
  const fit = () => {
    const width = stage.classList.contains('is-phone') ? 390 : 1200;
    const scale = Math.min(1, stage.clientWidth / width);
    frame.style.width = width + 'px';
    frame.style.height = stage.clientHeight / scale + 'px';
    frame.style.transform = 'scale(' + scale + ')';
  };
  const resize = new ResizeObserver(fit);
  resize.observe(stage);
  page.querySelectorAll('[data-screen]').forEach((button) => button.addEventListener('click', () => {
    stage.classList.toggle('is-phone', button.dataset.screen === 'phone');
    page.querySelectorAll('[data-screen]').forEach((item) => item.setAttribute('aria-pressed', String(item === button)));
    fit();
  }));
  element.querySelector('[data-theme-color]')?.addEventListener('click', () => {
    const input = element.elements.site_color;
    const color = saved.theme_color || '#4361ee';
    const picker = window.ElementManager?.getInstanceByElement?.(input);
    if (picker?.setValue) {
      picker.setValue(color);
    } else {
      input.value = color;
    }
    changed();
  });
  const changed = () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(show, 80);
  };
  element.addEventListener('input', changed);
  element.addEventListener('change', changed);
  element.addEventListener('colorpicker:change', changed);
  frame.addEventListener('load', show);
  frame.src = (RouterManager.config.base || '/') + 'knowledge';

  return () => {
    closed = true;
    window.clearTimeout(timer);
    resize.disconnect();
    Object.values(urls).forEach((item) => URL.revokeObjectURL(item.url));
  };
}
