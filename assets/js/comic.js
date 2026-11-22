(() => {
  const app = window.HNDashboard;
  const { element, excerpt, headline, metadata, fitSources, loadImage, onResize, qrLink } = app;
  const day = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
  const clock = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

  function panel(story, index, image) {
    const card = element('article', 'panel p' + (index + 1));
    const rank = element('span', 'rank', String(index + 1).padStart(2, '0'));
    const body = element('div', 'panel-body');
    body.append(headline(story));
    if (image) {
      const plate = element('figure');
      plate.append(image.cloneNode());
      body.append(plate);
    }
    card.append(rank, body);
    const summary = index === 0 && excerpt(story.preview?.description || story.excerpt, 140);
    if (summary) card.append(element('p', 'summary', summary));
    const meta = metadata(story);
    const source = meta.querySelector('.story-source');
    if (source) meta.append(source);
    card.append(meta);
    return card;
  }

  function fitTitles(page) {
    for (const title of page.querySelectorAll('h2')) {
      title.style.removeProperty('font-size');
      const area = title.parentElement;
      const fits = () => title.offsetHeight <= area.clientHeight && title.scrollWidth <= title.clientWidth + 1;
      if (fits()) continue;
      let high = Math.ceil(parseFloat(getComputedStyle(title).fontSize));
      let low = 1;
      while (high - low > 1) {
        const size = Math.floor((high + low) / 2);
        title.style.fontSize = size + 'px';
        if (fits()) low = size;
        else high = size;
      }
      title.style.fontSize = low + 'px';
    }
  }

  app.render = async (root, edition, { feed, qr }) => {
    const page = element('div', 'comic');
    const header = element('header');
    const label = element('strong', '', feed === 'new' ? 'Newest stories' : 'Top stories');
    const now = new Date();
    const issue = element('div', 'issue');
    issue.append(label, element('time', '', day.format(now)));
    header.append(element('h1', '', 'Hacker News'), element('div', 'rules'), issue,
      element('time', 'clock', clock.format(now)));
    const status = element('p', 'status');
    status.setAttribute('role', 'status');
    page.append(header, status);
    root.replaceChildren(page);

    if (!edition?.stories.length) {
      status.textContent = 'Waiting for Hacker News';
      return;
    }
    if (now / 1000 - edition.rankedAt >= 180) {
      status.textContent = 'Updated ' + clock.format(edition.rankedAt * 1000);
    }

    const stories = edition.stories.slice(0, 6);
    const image = await loadImage(stories[0]);
    const spread = element('div', 'spread');
    spread.dataset.count = stories.length;
    const upper = element('div', 'upper');
    upper.append(panel(stories[0], 0, image));
    spread.append(upper);
    if (stories.length > 1) {
      const rail = element('div', 'rail');
      stories.slice(1, 3).forEach((story, i) => rail.append(panel(story, i + 1)));
      upper.append(rail);
    }
    if (stories.length > 3) {
      const lower = element('div', 'lower');
      stories.slice(3).forEach((story, i) => lower.append(panel(story, i + 3)));
      spread.append(lower);
    }
    const leadQr = qr && qrLink(stories[0], 224);
    if (leadQr) header.append(leadQr);
    page.append(spread);

    function fit() {
      fitTitles(spread);
      fitSources(spread);
    }
    fit();
    onResize(fit);
  };
})();
