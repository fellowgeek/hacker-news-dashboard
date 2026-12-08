(() => {
  const app = window.HNDashboard;
  const dateFormat = new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric' });
  const timeFormat = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  const clockFormat = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
  const { element, excerpt, headline, metadata, fitSources, loadImage, onResize, qrLink } = app;
  function brief(story, allowDeck = false) {
    const article = element('article', 'paper-story');
    article.append(headline(story));
    const summary = story.preview?.description || story.excerpt;
    if (allowDeck && summary && summary.length <= 105) article.append(element('p', 'rail-deck', summary));
    article.append(metadata(story));
    return article;
  }
  function lead(story, image, withDeck) {
    const article = element('article', 'paper-lead');
    const copy = element('div', 'lead-copy');
    copy.append(headline(story));
    const summary = withDeck && excerpt(story.preview?.description || story.excerpt, 145);
    if (summary) copy.append(element('p', 'lead-deck', summary));
    article.append(copy);
    if (image) {
      article.classList.add('illustrated');
      const figure = element('figure', 'lead-figure');
      figure.append(image.cloneNode());
      article.append(figure);
    }
    article.append(metadata(story));
    return article;
  }
  function masthead(feed, rankedAt) {
    const header = element('header', 'masthead');
    const date = element('time', 'edition-date', dateFormat.format(rankedAt * 1000));
    date.dateTime = new Date(rankedAt * 1000).toISOString();
    const localTime = clockFormat.format(Date.now());
    const clock = element('time', 'edition-clock', localTime);
    clock.dateTime = localTime;
    const dateline = element('div', 'edition-dateline');
    dateline.append(date, clock);
    const section = element('div', 'edition-section');
    section.append(element('span', '', feed === 'new' ? 'New stories' : 'Top stories'));
    if (Date.now() / 1000 - rankedAt >= 180) {
      section.append(element('small', 'edition-state', 'Last updated ' + timeFormat.format(rankedAt * 1000)));
    }
    header.append(dateline, element('h1', '', 'Hacker News'), section);
    return header;
  }
  function makePage(edition, count, image, style, large, square) {
    const page = element('div', 'paper-page measuring');
    const firstBrief = style.singleRail ? 2 : 3;
    page.classList.toggle('large-type', large);
    page.classList.toggle('square-page', square);
    page.classList.toggle('compact', style.compact);
    page.classList.toggle('wide-heading', Boolean(style.wide && image));
    page.append(masthead(edition.feed, edition.rankedAt));
    const spread = element('div', 'paper-spread');
    const above = element('div', 'above-fold');
    above.append(lead(edition.stories[0], style.image && image, style.deck));
    if (count > 1) {
      const rail = element('section', 'paper-rail');
      rail.setAttribute('aria-label', 'More headlines');
      for (const story of edition.stories.slice(1, Math.min(firstBrief, count))) rail.append(brief(story, style.railDecks));
      above.append(rail);
    } else {
      above.classList.add('solo');
    }
    spread.append(above);
    if (count > firstBrief) {
      const below = element('section', 'paper-briefs');
      below.setAttribute('aria-label', 'In brief');
      below.style.setProperty('--columns', count - firstBrief);
      for (const story of edition.stories.slice(firstBrief, count)) below.append(brief(story));
      spread.append(below);
    } else {
      spread.classList.add('single-row');
    }
    page.append(spread);
    return page;
  }
  function fits(page) {
    const areas = page.querySelectorAll('.paper-spread, .above-fold, .paper-lead, .lead-copy, .paper-rail, .paper-briefs, .paper-story');
    if (page.classList.contains('wide-heading')) {
      const figure = page.querySelector('.lead-figure');
      if (figure && figure.clientHeight < page.clientHeight * .13) return false;
    }
    return Array.from(areas).every(node => node.scrollHeight <= node.clientHeight + 2 && node.scrollWidth <= node.clientWidth + 2);
  }
  function shortBriefs(page) {
    return Array.from(page.querySelectorAll('.paper-briefs h2')).every(title =>
      title.offsetHeight <= parseFloat(getComputedStyle(title).lineHeight) * 2 + 1);
  }
  app.render = async (root, edition, { feed, large, qr }) => {
    function updateClock() {
      const now = Date.now();
      const clock = root.querySelector('.edition-clock');
      if (clock) {
        const localTime = clockFormat.format(now);
        clock.textContent = localTime;
        clock.dateTime = localTime;
      }
      setTimeout(updateClock, 60000 - now % 60000);
    }
    updateClock();

    if (!edition?.stories.length) {
      const page = element('div', 'paper-page');
      page.append(masthead(feed, Date.now() / 1000));
      const status = element('p', 'waiting', 'Waiting for Hacker News');
      status.setAttribute('role', 'status');
      page.append(status);
      root.replaceChildren(page);
      return;
    }
    const image = await loadImage(edition.stories[0]);
    const leadQr = qr && qrLink(edition.stories[0], 160);

    function render() {
      const narrow = matchMedia('(max-width: 700px) and (max-aspect-ratio: 1/1)').matches;
      const square = !narrow && innerWidth / innerHeight < 1.55;
      const regular = { image: !square, deck: true, railDecks: true, compact: false };
      const compact = { ...regular, railDecks: false, compact: true };
      const six = Math.min(large || square ? 5 : 6, edition.stories.length);
      const five = Math.min(5, six);
      const choices = [];
      if (!large && !square && !narrow && edition.stories.length >= 7) choices.push([7, regular]);
      choices.push([six, regular], [six, { ...regular, railDecks: false }],
        [six, { ...regular, railDecks: false, wide: true }], [six, compact],
        [six, { ...compact, wide: true }], [five, { ...compact, singleRail: true }], [six, { image: false, deck: true, compact: true }],
        [five, { image: false, deck: true, compact: true }], [five, { image: false, deck: false, compact: true }]);
      // Give long headlines more column space before dropping another story.
      for (let count = five; count >= 2; count--) {
        choices.push([count, { singleRail: true, compact: true }]);
      }
      let next;
      for (const [count, style] of choices) {
        next?.remove();
        next = makePage(edition, count, image, style, large, square);
        root.append(next);
        const topRail = next.querySelector('.paper-rail .paper-story');
        if (topRail) {
          const title = topRail.querySelector('h2');
          topRail.classList.add('display-title');
          if (title.offsetHeight > parseFloat(getComputedStyle(title).lineHeight) * 2 + 1) {
            topRail.classList.remove('display-title');
          }
        }
        for (const title of next.querySelectorAll('.paper-briefs h2')) {
          const line = parseFloat(getComputedStyle(title).lineHeight);
          if (title.offsetHeight > 3 * line + 1) title.parentElement.classList.add('wordy');
        }
        fitSources(next);
        if (narrow || (fits(next) && (count < 7 || shortBriefs(next)))) break;
      }
      if (!narrow && !fits(next)) {
        next.classList.add('index-layout');
        for (const size of [48, 42, 38, 34]) {
          next.style.setProperty('--index-size', size);
          fitSources(next);
          if (fits(next)) break;
        }
      }
      const focusedId = document.activeElement.dataset.story;
      if (leadQr) next.querySelector('.edition-section').prepend(leadQr);
      root.replaceChildren(next);
      next.classList.remove('measuring');
      if (focusedId) next.querySelector('a[data-story="' + CSS.escape(focusedId) + '"]')?.focus({ preventScroll: true });
    }
    render();
    onResize(render);
  };
})();
