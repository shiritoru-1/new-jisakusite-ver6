const box = document.getElementById('blog');

/* 日英切替（js/site-controls.js が localStorage とイベントで知らせる） */
const lang = () => {
  try { return localStorage.getItem('shr-lang') === 'en' ? 'en' : 'ja'; }
  catch (e) { return 'ja'; }
};
const TEXT = {
  ja: {
    lead: '2ヶ月に一回くらいは更新したいね...',
    back: '記事一覧に戻る',
    notFound: '記事が見つかりません。',
    failed: (m) => `表示できませんでした: ${m}`,
    loadFailed: (url, status) => `${url} が読み込めません (${status})`
  },
  en: {
    lead: "I'd like to update this about once every two months...",
    back: 'Back to the post list',
    notFound: 'Post not found.',
    failed: (m) => `Could not display this page: ${m}`,
    loadFailed: (url, status) => `Could not load ${url} (${status})`
  }
};
const text = () => TEXT[lang()];
const pick = (post, key) => (lang() === 'en' && post[key + '_en']) || post[key];

function el(tag, text, attrs = {}) {
  const e = document.createElement(tag);
  e.textContent = text;
  for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, v);
  return e;
}

async function load(url) {
  const r = await fetch(url, { cache: 'no-cache' });
  if (!r.ok) throw new Error(text().loadFailed(url, r.status));
  return r.text();
}

async function main() {
  const posts = JSON.parse(await load('posts.json')).sort((a, b) => b.date.localeCompare(a.date));
  const id = new URLSearchParams(location.search).get('post');

  if (!id) {
    const ul = el('ul', '', { class: 'posts' });
    for (const p of posts) {
      const li = el('li', '');
      const meta = el('div', '', { class: 'meta' });
      for (const t of pick(p, 'tags') || []) meta.append(el('span', t, { class: 'tag' }));
      meta.append(el('time', p.date));
      li.append(el('a', pick(p, 'title'), { href: `?post=${encodeURIComponent(p.id)}` }), el('p', pick(p, 'desc') || ''), meta);
      ul.append(li);
    }
    box.replaceChildren(
      el('h1', 'blog'),
      el('p', text().lead, { class: 'lead' }),
      ul
    );
    return;
  }

  // 一覧にある記事だけを読み込む
  const post = posts.find(p => p.id === id);
  const back = el('a', text().back, { href: 'index.html' });
  if (!post) return box.replaceChildren(el('p', text().notFound), back);

  const body = el('div', '', { class: 'body' });
  /* 英語版（posts/<id>.en.md）があればそちら、無ければ日本語版 */
  let md;
  if (lang() === 'en') {
    try { md = await load(`posts/${encodeURIComponent(post.id)}.en.md`); }
    catch (e) { md = await load(`posts/${encodeURIComponent(post.id)}.md`); }
  } else {
    md = await load(`posts/${encodeURIComponent(post.id)}.md`);
  }
  body.innerHTML = marked.parse(md);
  document.title = pick(post, 'title');
  box.replaceChildren(el('h1', pick(post, 'title')), el('time', post.date), body, back);
}

function run() {
  main().catch(e => { box.textContent = text().failed(e.message); });
}
window.addEventListener('shr:langchange', run);
run();