/**
 * modules/chat/admin.js
 *
 * กล่องแชตของลูกค้า และหน้าแชตของเจ้าหน้าที่
 */
EventManager.on('router:initialized', () => {
  RouterManager.register('/chat-desk', {
    template: 'chat/desk.html',
    title: '{LNG_Chat}',
    requireAuth: true
  });
});

/**
 * ส่วนที่ใช้ร่วมกันของทั้งสองฝั่ง ข้อความทั้งหมดใส่ด้วย textContent
 */
const ChatView = {
  BOT: 0,
  WAITING: 1,
  TALKING: 2,
  CLOSED: 3,

  CUSTOMER: 0,
  SYSTEM: 1,
  AGENT: 2,

  t(key) {
    return Now.translate(key);
  },

  node(tag, className = '', text = '') {
    const element = document.createElement(tag);
    if (className !== '') {
      element.className = className;
    }
    if (text !== '') {
      element.textContent = text;
    }
    return element;
  },

  /**
   * เรียก API คืนค่า data โยน Error พร้อมข้อความและ errors ของแต่ละช่องเมื่อไม่สำเร็จ
   */
  async call(method, action, params) {
    // ถามข้อความใหม่ด้วย URL เดิมซ้ำ ๆ คำตอบที่แคชไว้ใช้ไม่ได้
    const options = method === 'get' ? {cache: {enabled: false}, deduplicate: false} : {};
    const response = await ApiService[method]('api/chat/' + action, params, options);
    const body = response?.data;
    if (!response?.success || !body?.success) {
      const error = new Error(this.t(body?.message || 'Could not send your message right now. Please try again.'));
      error.fields = body?.errors || {};
      error.status = response?.status || 0;
      throw error;
    }
    return body.data;
  },

  /**
   * ข้อความที่มีลิงก์ http(s) กดได้
   */
  text(text) {
    const result = this.node('p', 'chat-widget__text');
    const pattern = /https?:\/\/[^\s<>"]+/g;
    let last = 0;
    for (const match of text.matchAll(pattern)) {
      result.append(text.slice(last, match.index));
      const link = this.node('a', 'chat-widget__inline-link', this.shortLink(match[0]));
      link.href = match[0];
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.title = match[0];
      result.append(link);
      last = match.index + match[0].length;
    }
    result.append(text.slice(last));
    return result;
  },

  shortLink(url) {
    let visible = url;
    try {
      const parsed = new URL(url);
      visible = parsed.host + decodeURIComponent(parsed.pathname) + (parsed.search ? '?...' : '');
    } catch (error) {
      // แสดงตามที่พิมพ์มา
    }
    return visible.length > 44 ? visible.slice(0, 41) + '...' : visible;
  },

  /**
   * @param {Object} message
   * @param {number} mine ผู้ส่งที่อยู่ด้านขวา
   */
  message(message, mine) {
    const role = message.sender === mine ? 'user' : 'assistant';
    const article = this.node('article', 'chat-widget__message chat-widget__message--' + role);
    if (message.sender === this.SYSTEM) {
      article.classList.add('chat-widget__message--system');
    }
    const bubble = this.node('div', 'chat-widget__bubble');
    if (message.name) {
      bubble.append(this.node('strong', 'chat-widget__name', message.name));
    }
    // คำตอบที่ AI เขียนเป็นข้อความล้วน ลิงก์มาจากบทความด้านล่างเท่านั้น
    bubble.append(message.ai ? this.node('p', 'chat-widget__text', message.text) : this.text(message.text));
    if (message.ai) {
      bubble.append(this.node('p', 'chat-widget__ai', this.t('Written by AI from the articles below. It can be wrong, please check the article.')));
    }
    if (message.articles?.length) {
      const cards = this.node('div', 'chat-widget__cards');
      message.articles.forEach((item) => cards.append(this.card(item)));
      bubble.append(cards);
    }
    article.append(bubble);
    return article;
  },

  card(item) {
    const card = this.node('section', 'chat-widget__card');
    card.append(this.node('h3', 'chat-widget__card-title', item.topic), this.node('p', 'chat-widget__card-description', item.excerpt));
    const link = this.node('a', 'chat-widget__card-link', this.t('Read this article'));
    link.href = 'knowledge-article?id=' + Number(item.id);
    link.target = '_blank';
    link.rel = 'noopener';
    card.append(link);
    return card;
  },

  typing() {
    const article = this.node('article', 'chat-widget__message chat-widget__message--assistant');
    const bubble = this.node('div', 'chat-widget__bubble');
    const dots = this.node('span', 'chat-widget__typing');
    dots.append(this.node('span'), this.node('span'), this.node('span'));
    bubble.append(dots);
    article.append(bubble);
    return article;
  }
};

/**
 * กล่องแชตมุมจอ แสดงในหน้าคลังความรู้และหน้า Ticket ของผู้ที่ไม่ใช่เจ้าหน้าที่
 */
const ChatWidget = {
  PATHS: ['/', '/knowledge', '/knowledge-article', '/helpdesk', '/helpdesk-receive', '/helpdesk-detail'],
  STORAGE_KEY: 'helpdesk_chat_open',

  root: null,
  timer: 0,
  open: false,
  loading: false,
  polling: false,
  form: false,
  unread: 0,
  error: '',
  state: null,
  messages: [],

  async route(path) {
    // หน้าแรกของเจ้าหน้าที่คือสรุป Ticket ไม่ใช่หน้าของลูกค้า
    if (!this.PATHS.includes(path) || (path === '/' && !document.querySelector('[data-site]'))) {
      this.hide();
      return;
    }
    try {
      this.receive(await ChatView.call('get', 'index/get', {after: this.lastId()}));
    } catch (error) {
      this.hide();
      return;
    }
    if (!this.state?.enabled) {
      this.hide();
      return;
    }
    this.render();
    this.schedule();
  },

  hide() {
    window.clearTimeout(this.timer);
    this.root?.remove();
    this.root = null;
  },

  lastId() {
    return this.messages.length ? this.messages[this.messages.length - 1].id : 0;
  },

  /**
   * รวมข้อความใหม่ คำขอที่ซ้อนกันอาจได้ข้อความเดิมซ้ำ
   */
  receive(state) {
    if (!state) {
      return;
    }
    const sameRoom = this.state?.room === state.room;
    if (!sameRoom) {
      this.messages = [];
    }
    const last = this.lastId();
    const added = (state.messages || []).filter((item) => item.id > last);
    this.messages.push(...added);
    this.state = state;
    if (sameRoom && !this.open) {
      this.unread += added.filter((item) => item.sender === ChatView.AGENT).length;
    }
  },

  /**
   * ถามข้อความใหม่เฉพาะเมื่อส่งเรื่องถึงเจ้าหน้าที่แล้ว
   */
  schedule() {
    window.clearTimeout(this.timer);
    const active = this.state && (this.state.status === ChatView.WAITING || this.state.status === ChatView.TALKING);
    if (!this.root || !active) {
      return;
    }
    this.timer = window.setTimeout(() => this.poll(), document.hidden ? 20000 : this.open ? 4000 : 12000);
  },

  async poll() {
    if (!this.loading) {
      try {
        const before = this.lastId() + '|' + this.state.status;
        this.receive(await ChatView.call('get', 'index/get', {after: this.lastId()}));
        if (!this.state.enabled) {
          this.hide();
          return;
        }
        if (this.root && before !== this.lastId() + '|' + this.state.status) {
          this.update();
        }
      } catch (error) {
        // ลองใหม่รอบถัดไป
      }
    }
    this.schedule();
  },

  render() {
    if (this.root) {
      this.update();
      return;
    }
    const t = (key) => Utils.string.escape(ChatView.t(key));
    this.open = window.sessionStorage.getItem(this.STORAGE_KEY) === '1';
    this.root = ChatView.node('div', 'chat-widget');
    this.root.innerHTML = `
      <button type="button" class="chat-widget__toggle" aria-expanded="false" aria-controls="chat-widget-panel">
        <span class="chat-widget__toggle-icon" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 15a4 4 0 0 1-4 4H7l-4 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"></path>
          </svg>
        </span>
        <span class="chat-widget__toggle-label">${t('Chat with us')}</span>
        <span class="chat-widget__badge" hidden></span>
      </button>
      <section id="chat-widget-panel" class="chat-widget__panel" role="dialog" aria-labelledby="chat-widget-title" hidden>
        <header class="chat-widget__header">
          <div class="chat-widget__header-text">
            <h2 id="chat-widget-title" class="chat-widget__title">${t('Chat with us')}</h2>
            <p class="chat-widget__status" aria-live="polite"></p>
          </div>
          <button type="button" class="chat-widget__end">${t('End chat')}</button>
          <button type="button" class="chat-widget__close" aria-label="${t('Close')}">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
              <path d="M18 6 6 18M6 6l12 12"></path>
            </svg>
          </button>
        </header>
        <div class="chat-widget__messages" aria-live="polite"></div>
        <form class="chat-widget__request" autocomplete="on" novalidate hidden>
          <p>${t('Leave your details so that our staff can answer you, also by email if you leave.')}</p>
          <label data-guest>${t('Name')}<input type="text" name="name" maxlength="100" autocomplete="name"></label>
          <label data-guest>${t('Email')}<input type="email" name="email" maxlength="190" autocomplete="email"></label>
          <label data-question>${t('What do you need help with?')}<textarea name="text" rows="3" maxlength="2000"></textarea></label>
          <p class="chat-widget__error" role="alert" hidden></p>
          <div>
            <button type="submit" class="btn btn-primary">${t('Send to our staff')}</button>
            <button type="button" class="btn" data-cancel>${t('Back to the chat')}</button>
          </div>
        </form>
        <form class="chat-widget__composer" autocomplete="off">
          <div class="chat-widget__composer-row">
            <textarea class="chat-widget__input" rows="1" maxlength="2000" aria-label="${t('Type your question')}"></textarea>
            <button type="submit" class="chat-widget__submit" aria-label="${t('Send')}">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="m22 2-7 20-4-9-9-4z"></path>
                <path d="M22 2 11 13"></path>
              </svg>
            </button>
          </div>
          <p class="chat-widget__note" hidden>${t('AI may answer you here. Do not type passwords or card numbers.')}</p>
        </form>
      </section>`;
    document.body.append(this.root);
    this.bind();
    this.update();
  },

  find(name) {
    return this.root.querySelector('.chat-widget__' + name);
  },

  bind() {
    const input = this.find('input');
    this.find('toggle').addEventListener('click', () => this.toggle(true));
    this.find('close').addEventListener('click', () => this.toggle(false));
    this.root.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && this.open) {
        this.toggle(false);
      }
    });
    this.find('composer').addEventListener('submit', (event) => {
      event.preventDefault();
      this.send(input.value.trim());
    });
    input.addEventListener('input', () => this.resize());
    input.addEventListener('keydown', (event) => {
      // Enter ระหว่างเลือกคำของแป้นพิมพ์ไม่ใช่การส่ง
      if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        this.find('composer').requestSubmit();
      }
    });
    this.find('end').addEventListener('click', () => this.end());
    const request = this.find('request');
    request.addEventListener('submit', (event) => {
      event.preventDefault();
      this.handoff(Object.fromEntries(new FormData(request)));
    });
    request.querySelector('[data-cancel]').addEventListener('click', () => {
      this.form = false;
      this.update();
    });
  },

  toggle(open) {
    this.open = open;
    if (open) {
      this.unread = 0;
    }
    window.sessionStorage.setItem(this.STORAGE_KEY, open ? '1' : '0');
    this.update();
    this.schedule();
    (open ? this.find('input') : this.find('toggle')).focus();
  },

  resize() {
    const input = this.find('input');
    input.style.height = 'auto';
    input.style.height = Math.max(44, Math.min(input.scrollHeight, 120)) + 'px';
  },

  update() {
    const status = this.state.status;
    const withStaff = status === ChatView.WAITING || status === ChatView.TALKING;
    const toggle = this.find('toggle');
    this.root.classList.toggle('chat-widget--open', this.open);
    document.documentElement.classList.toggle('chat-widget-open', this.open);
    this.find('panel').hidden = !this.open;
    toggle.hidden = this.open;
    toggle.setAttribute('aria-expanded', String(this.open));
    const badge = this.find('badge');
    badge.hidden = this.unread === 0;
    badge.textContent = this.unread;
    this.find('end').hidden = !withStaff;
    this.find('status').textContent = ChatView.t({
      [ChatView.WAITING]: 'Waiting for our staff',
      [ChatView.TALKING]: 'You are talking to our staff',
      [ChatView.CLOSED]: 'This chat has ended'
    }[status] || 'Answers from the knowledge base');

    const request = this.find('request');
    const showForm = this.form && !withStaff;
    request.hidden = !showForm;
    this.find('composer').hidden = showForm;
    request.querySelectorAll('[data-guest]').forEach((item) => {
      item.hidden = this.state.is_login === 1;
    });
    request.querySelector('[data-question]').hidden = this.hasQuestion();
    this.root.querySelectorAll('button[type=submit]').forEach((button) => {
      button.disabled = this.loading;
    });
    this.find('input').placeholder = ChatView.t(withStaff ? 'Type your message to our staff' : 'Type your question');

    this.find('note').hidden = this.state.ai !== 1 || withStaff;

    const box = this.find('messages');
    const items = [ChatView.message({sender: ChatView.SYSTEM, text: this.state.greeting}, ChatView.CUSTOMER)];
    this.messages.forEach((message, index) => {
      const item = ChatView.message(message, ChatView.CUSTOMER);
      if (message.handoff && index === this.messages.length - 1 && !withStaff) {
        item.querySelector('.chat-widget__bubble').append(this.staffButton());
      }
      items.push(item);
    });
    if (this.messages.length === 0) {
      items[0].querySelector('.chat-widget__bubble').append(this.staffButton());
    }
    if (this.loading) {
      items.push(ChatView.typing());
    }
    if (this.error !== '') {
      const item = ChatView.message({sender: ChatView.SYSTEM, text: this.error}, ChatView.CUSTOMER);
      item.classList.add('chat-widget__message--error');
      items.push(item);
    }
    box.replaceChildren(...items);
    // คำตอบที่ยาวกว่ากล่องเริ่มอ่านจากบรรทัดแรก
    box.scrollTop = items[items.length - 1].getBoundingClientRect().top - box.getBoundingClientRect().top + box.scrollTop - 12;
  },

  hasQuestion() {
    return this.state.status !== ChatView.CLOSED && this.messages.some((item) => item.sender === ChatView.CUSTOMER);
  },

  staffButton() {
    const wrap = ChatView.node('div', 'chat-widget__bubble-actions');
    const button = ChatView.node('button', 'chat-widget__bubble-action', ChatView.t('Talk to our staff'));
    button.type = 'button';
    button.addEventListener('click', () => {
      if (this.state.is_login === 1 && this.hasQuestion()) {
        this.handoff({});
        return;
      }
      this.form = true;
      this.update();
      this.find('request').querySelector('label:not([hidden]) input, label:not([hidden]) textarea').focus();
    });
    wrap.append(button);
    return wrap;
  },

  /**
   * ส่งคำขอ ระหว่างรอแสดงว่ากำลังพิมพ์ คืนค่า Error เมื่อไม่สำเร็จ
   */
  async post(action, params) {
    if (this.loading) {
      return new Error('');
    }
    this.loading = true;
    this.error = '';
    this.update();
    let failed = null;
    try {
      this.receive(await ChatView.call('post', 'index/' + action, {...params, after: this.lastId()}));
    } catch (error) {
      failed = error;
    }
    this.loading = false;
    return failed;
  },

  async send(text) {
    if (text === '' || this.loading) {
      return;
    }
    const failed = await this.post('send', {text});
    if (!this.root) {
      return;
    }
    if (failed) {
      this.error = failed.message;
    } else {
      this.find('input').value = '';
      this.resize();
    }
    this.update();
    this.schedule();
    this.find('input').focus();
  },

  async handoff(values) {
    const failed = await this.post('handoff', values);
    if (!this.root) {
      return;
    }
    const message = this.find('error');
    message.hidden = true;
    if (!failed) {
      this.form = false;
    } else if (this.form) {
      const labels = {name: 'Name', email: 'Email', text: 'What do you need help with?'};
      const fields = Object.keys(failed.fields).filter((key) => labels[key]);
      message.textContent = fields.length ? ChatView.t('Please check') + ': ' + fields.map((key) => ChatView.t(labels[key])).join(', ') : failed.message;
      message.hidden = false;
    } else {
      this.error = failed.message;
    }
    this.update();
    this.schedule();
  },

  async end() {
    if (!window.confirm(ChatView.t('End this chat?'))) {
      return;
    }
    const failed = await this.post('end', {});
    if (!this.root) {
      return;
    }
    this.error = failed ? failed.message : '';
    this.update();
    this.schedule();
  }
};

EventManager.on('route:changed', (event) => {
  document.documentElement.classList.remove('chat-widget-open');
  ChatWidget.route(event?.data?.path ?? event?.path);
});

/**
 * หน้าแชตของเจ้าหน้าที่
 *
 * @param {HTMLElement} element
 */
function initChatDesk(element) {
  const t = (key) => ChatView.t(key);
  const $ = (name) => element.querySelector('[data-chat="' + name + '"]');
  const node = ChatView.node.bind(ChatView);
  let stopped = false;
  let listTimer = 0;
  let roomTimer = 0;
  let closed = 0;
  let current = 0;
  let room = null;
  let messages = [];
  let waiting = null;
  const title = document.title;

  const lastId = () => (messages.length ? messages[messages.length - 1].id : 0);
  const fail = (error) => {
    if (error.message !== '') {
      NotificationManager.error(error.message);
    }
  };

  function drawRooms(data) {
    const items = data.rooms.map((item) => {
      const button = node('button', 'chat-desk__room' + (item.id === current ? ' is-current' : '') + (item.unread ? ' is-unread' : ''));
      button.type = 'button';
      const head = node('span', 'chat-desk__room-head');
      head.append(node('strong', '', item.name), node('span', 'chat-desk__state is-status' + item.status, stateText(item)));
      button.append(head, node('span', 'chat-desk__room-text', item.text));
      button.addEventListener('click', () => openRoom(item.id));
      return button;
    });
    $('rooms').replaceChildren(...items);
    $('empty').hidden = items.length > 0;
    if (!closed) {
      const count = data.rooms.filter((item) => item.status === ChatView.WAITING).length;
      document.title = (count ? '(' + count + ') ' : '') + title;
      if (waiting !== null && count > waiting) {
        NotificationManager.info(t('A customer is waiting in the chat'));
      }
      waiting = count;
    }
  }

  function stateText(item) {
    if (item.status === ChatView.WAITING) {
      return t('Waiting');
    }
    if (item.status === ChatView.CLOSED) {
      return t('Ended');
    }
    return item.agent || t('Talking');
  }

  async function loadRooms() {
    window.clearTimeout(listTimer);
    const view = closed;
    try {
      const data = await ChatView.call('get', 'desk/rooms', {closed: view});
      if (!stopped && view === closed) {
        drawRooms(data);
      }
    } catch (error) {
      if (error.status === 401 || error.status === 403) {
        return;
      }
    }
    if (!stopped) {
      window.clearTimeout(listTimer);
      listTimer = window.setTimeout(loadRooms, document.hidden ? 15000 : 5000);
    }
  }

  function receive(data) {
    if (stopped || !data || data.id !== current) {
      return;
    }
    const last = lastId();
    const added = data.messages.filter((item) => item.id > last);
    const changed = !room || added.length > 0 || ['status', 'agent_id', 'helpdesk_id', 'online'].some((key) => room[key] !== data[key]);
    messages.push(...added);
    if (data.options) {
      setTicketForm(data);
    }
    room = {...room, ...data};
    if (changed) {
      drawRoom(added.length > 0);
    }
  }

  function setTicketForm(data) {
    const form = $('ticket');
    form.elements.subject.value = data.subject;
    ['category', 'priority'].forEach((key) => {
      form.elements[key].replaceChildren(...data.options[key].map((item) => new Option(item.text, item.value)));
    });
  }

  function drawRoom(scroll) {
    const active = room.status !== ChatView.CLOSED;
    element.classList.add('has-room');
    $('none').hidden = true;
    $('room').hidden = false;
    $('name').textContent = room.customer.name;
    $('email').textContent = [
      room.customer.email,
      room.customer.is_member ? t('Member') : t('Not a member, email not verified'),
      active ? t(room.online ? 'In the chat now' : 'Not in the chat now') : ''
    ].filter(Boolean).join(' · ');
    $('accept').hidden = !active || room.is_mine === 1;
    $('accept').textContent = room.status === ChatView.WAITING ? t('Take this chat') : t('Take over from %s').replace('%s', room.agent);
    $('close').hidden = !active;
    $('make').hidden = !active || room.helpdesk_id > 0;
    $('open').hidden = room.helpdesk_id === 0;
    $('open').href = '/helpdesk-detail?id=' + room.helpdesk_id;
    $('reply').hidden = !active || room.is_mine !== 1;
    if (!active || room.helpdesk_id > 0) {
      $('ticket').hidden = true;
    }
    const box = $('messages');
    const atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
    box.replaceChildren(...messages.map((item) => ChatView.message(item, ChatView.AGENT)));
    if (scroll && atEnd || box.scrollTop === 0) {
      box.scrollTop = box.scrollHeight;
    }
  }

  async function openRoom(id) {
    current = id;
    room = null;
    messages = [];
    $('ticket').hidden = true;
    $('text').value = '';
    $('messages').replaceChildren();
    await loadRoom();
    loadRooms();
  }

  async function loadRoom() {
    window.clearTimeout(roomTimer);
    const id = current;
    if (!id || stopped) {
      return;
    }
    try {
      receive(await ChatView.call('get', 'desk/get', {id, after: lastId()}));
    } catch (error) {
      if (id === current && !room) {
        current = 0;
        fail(error);
        return;
      }
    }
    if (id === current && !stopped && room?.status !== ChatView.CLOSED) {
      window.clearTimeout(roomTimer);
      roomTimer = window.setTimeout(loadRoom, document.hidden ? 10000 : 3000);
    }
  }

  async function act(action, params = {}) {
    const buttons = element.querySelectorAll('[data-chat=room] button');
    buttons.forEach((button) => {
      button.disabled = true;
    });
    let done = false;
    try {
      receive(await ChatView.call('post', 'desk/' + action, {...params, id: current, after: lastId()}));
      done = true;
    } catch (error) {
      fail(error);
      loadRoom();
    }
    buttons.forEach((button) => {
      button.disabled = false;
    });
    loadRooms();
    return done;
  }

  $('accept').addEventListener('click', async () => {
    if (await act('accept', {agent_id: room.agent_id})) {
      $('text').focus();
    }
  });
  $('close').addEventListener('click', () => {
    if (window.confirm(t('End this chat?'))) {
      act('close');
    }
  });
  $('back').addEventListener('click', () => {
    window.clearTimeout(roomTimer);
    current = 0;
    room = null;
    element.classList.remove('has-room');
    $('room').hidden = true;
    $('none').hidden = false;
    loadRooms();
  });
  $('make').addEventListener('click', () => {
    $('ticket').hidden = !$('ticket').hidden;
  });
  $('ticket').addEventListener('submit', (event) => {
    event.preventDefault();
    act('ticket', Object.fromEntries(new FormData($('ticket'))));
  });
  $('reply').addEventListener('submit', async (event) => {
    event.preventDefault();
    const text = $('text').value.trim();
    if (text !== '' && !$('reply').querySelector('button').disabled && await act('send', {text})) {
      $('text').value = '';
      $('messages').scrollTop = $('messages').scrollHeight;
    }
    $('text').focus();
  });
  $('text').addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      $('reply').requestSubmit();
    }
  });
  $('view').addEventListener('change', () => {
    closed = Number($('view').value);
    loadRooms();
  });

  const id = Number(new URLSearchParams(window.location.search).get('id'));
  if (id > 0) {
    openRoom(id);
  } else {
    loadRooms();
  }

  return () => {
    stopped = true;
    window.clearTimeout(listTimer);
    window.clearTimeout(roomTimer);
  };
}
