(() => {
  const numbers = new Intl.NumberFormat();

  function age(seconds) {
    const minutes = Math.max(0, Math.floor((Date.now() / 1000 - seconds) / 60));
    if (!minutes) return 'just now';
    for (const [unit, length] of [['year', 525600], ['month', 43200], ['day', 1440], ['hour', 60], ['minute', 1]]) {
      const count = Math.floor(minutes / length);
      if (count) return count + ' ' + unit + (count === 1 ? '' : 's') + ' ago';
    }
  }

  function storyLink(story) {
    try {
      const article = new URL(story.articleUrl);
      if (['https:', 'http:'].includes(article.protocol)) return article.href;
    } catch { /* HN text posts link to the discussion. */ }
    return 'https://news.ycombinator.com/item?id=' + encodeURIComponent(story.id);
  }

  function qrLink(story, size) {
    const link = element('a', 'lead-qr');
    const discussion = 'https://news.ycombinator.com/item?id=' + encodeURIComponent(story.id);
    for (const url of new Set([storyLink(story), discussion])) {
      link.replaceChildren();
      try {
        new QRCode(link, { text: url, width: size, height: size,
          correctLevel: QRCode.CorrectLevel.M, colorDark: '#111111', colorLight: '#ffffff' });
        link.href = url;
        link.setAttribute('aria-label', 'Open the lead story');
        return link;
      } catch { /* A long publisher URL may exceed QR capacity. Try the HN item. */ }
    }
    return null;
  }

  function element(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }
  function excerpt(text, budget) {
    if (!text) return '';
    const sentence = text.match(/^.*?[.!?](?=\s|$)/u)?.[0] || text;
    if (sentence.length <= budget) return sentence;
    const cut = sentence.slice(0, budget - 1).replace(/\s+\S*$/u, '').trimEnd();
    return (cut || sentence.slice(0, budget - 1)) + '…';
  }
  function headline(story) {
    const heading = element('h2', 'story-title');
    const link = element('a', '', story.title);
    link.href = storyLink(story);
    link.dataset.story = story.id;
    heading.append(link);
    return heading;
  }
  function metadata(story) {
    const line = element('p', 'story-meta');
    let publisher = story.preview?.siteName;
    if (!publisher) {
      publisher = new URL(storyLink(story)).hostname.replace(/^www\./, '');
    }
    if (publisher) line.append(element('span', 'story-source', publisher));
    if (Number.isFinite(story.time)) {
      const time = element('time', 'story-age', age(story.time));
      time.dateTime = new Date(story.time * 1000).toISOString();
      line.append(time);
    }
    if (Number.isFinite(story.score)) {
      const points = element('span', 'story-points');
      const visual = element('span', '', '▲ ' + numbers.format(story.score));
      visual.setAttribute('aria-hidden', 'true');
      points.append(visual, element('span', 'sr-only', story.score + ' points on Hacker News'));
      line.append(points);
    }
    return line;
  }
  function fitSources(page) {
    for (const line of page.querySelectorAll('.story-meta')) {
      const source = line.querySelector('.story-source');
      if (!source) continue;
      source.hidden = false;
      if (line.scrollWidth > line.clientWidth + 1) source.hidden = true;
    }
  }
  function loadImage(story) {
    const source = story.preview?.image;
    if (!source?.cacheId) return Promise.resolve(null);
    const img = new Image();
    img.alt = source.alt || '';
    img.width = source.width;
    img.height = source.height;
    return new Promise(resolve => {
      function finish(value) {
        clearTimeout(timer);
        img.onload = img.onerror = null;
        resolve(value);
      }
      const timer = setTimeout(() => finish(null), 2200);
      img.onload = () => finish(img);
      img.onerror = () => finish(null);
      img.src = 'index.php?image=' + encodeURIComponent(source.cacheId);
    });
  }
  function onResize(render) {
    let frame;
    const schedule = () => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(render);
    };
    window.addEventListener('resize', schedule);
    document.fonts?.addEventListener('loadingdone', schedule);
    document.fonts?.ready.then(schedule);
  }

  window.HNDashboard = { element, excerpt, headline, metadata, fitSources, loadImage, onResize, qrLink };
  document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('dashboard');
    const edition = JSON.parse(document.getElementById('edition').textContent);
    window.HNDashboard.render(root, edition, {
      feed: root.dataset.feed,
      qr: root.dataset.qr === '1',
      large: root.dataset.large === '1',
    });
  });
})();
