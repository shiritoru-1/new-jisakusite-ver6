const box = document.getElementById('blog');

function el(tag, text, attrs = {}) {
  const e = document.createElement(tag);
  e.textContent = text;
  for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, v);
  return e;
}

async function load(url) {
  const r = await fetch(url, { cache: 'no-cache' });
  if (!r.ok) throw new Error(`${url} が読み込めません (${r.status})`);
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
      for (const t of p.tags || []) meta.append(el('span', t, { class: 'tag' }));
      meta.append(el('time', p.date));
      li.append(el('a', p.title, { href: `?post=${encodeURIComponent(p.id)}` }), el('p', p.desc || ''), meta);
      ul.append(li);
    }
    box.replaceChildren(
      el('h1', 'blog'),
      el('p', '2ヶ月に一回くらいは更新したいね...', { class: 'lead' }),
      ul
    );
    return;
  }

  // 一覧にある記事だけを読み込む
  const post = posts.find(p => p.id === id);
  const back = el('a', '記事一覧に戻る', { href: 'index.html' });
  if (!post) return box.replaceChildren(el('p', '記事が見つかりません。'), back);

  const body = el('div', '', { class: 'body' });
  body.innerHTML = marked.parse(await load(`posts/${encodeURIComponent(post.id)}.md`));
  document.title = post.title;
  box.replaceChildren(el('h1', post.title), el('time', post.date), body, back);
}

main().catch(e => { box.textContent = `表示できませんでした: ${e.message}`; });