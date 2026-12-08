(() => {
  const app = window.HNDashboard;
  const { element, excerpt, headline, metadata, qrLink } = app;
  const dateFormat = new Intl.DateTimeFormat(undefined, {
    weekday: 'long', month: 'long', day: 'numeric', year: 'numeric',
  });
  const timeFormat = new Intl.DateTimeFormat(undefined, {
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  });
  const holdTime = 15000;

  // Adapted from Jaume Sánchez's Clouds using CSS 3D Transforms (DgQzLv).
  // The original texture and its MIT license are bundled with the dashboard.
  function createCloud([x, y, depth, size, drift, tone]) {
    const base = element('div', 'clouds-base');
    const driftTime = 44 + Math.random() * 26;
    base.dataset.tone = tone;
    base.style.left = x + '%';
    base.style.top = y + '%';
    base.style.setProperty('--depth', depth + 'px');
    base.style.setProperty('--drift', drift + 'vw');
    base.style.setProperty('--drift-time', driftTime + 's');
    base.style.setProperty('--drift-phase', (-driftTime * (.18 + Math.random() * .24)) + 's');
    base.style.setProperty('--rise', (-.8 - Math.random() * 1.6) + 'vh');

    const count = 7 + Math.round(Math.random() * 4);
    for (let index = 0; index < count; index++) {
      const layer = element('div', 'clouds-layer');
      const spreadX = (256 - Math.random() * 512) * .28 / 256 * 100;
      const spreadY = (256 - Math.random() * 512) * .2 / 256 * 100;
      const z = 100 - Math.random() * 200;
      const angle = Math.random() * 360;
      const scale = size * (.35 + Math.random() * .85);
      layer.style.setProperty('--offset', `translate3d(${spreadX}%, ${spreadY}%, ${z}px)`);
      layer.style.setProperty('--angle', angle + 'deg');
      layer.style.setProperty('--scale', scale);
      layer.style.setProperty('--turn-time', (80 + Math.random() * 110) + 's');
      base.append(layer);
    }
    return base;
  }

  function generateSky() {
    const sky = element('div', 'clouds-sky');
    const world = element('div', 'clouds-world');
    const formations = [
      [59, 84, -155, 1.1, 8, 'distant'],
      [73, 40, -55, 1, -5, 'blue'],
      [96, 38, 4, 1.1, -6, 'sunlit'],
      [90, 64, 65, 1.4, -8, 'blue'],
      [96, 93, 145, 1.65, -12, 'distant'],
    ];
    world.append(...formations.map(createCloud));
    sky.setAttribute('aria-hidden', 'true');
    sky.append(world);
    return sky;
  }

  function button(className, label) {
    const control = element('button', className);
    control.type = 'button';
    control.setAttribute('aria-label', label);
    control.title = label;
    return control;
  }

  function storyView(story, index, total) {
    const article = element('article', 'clouds-story');
    article.setAttribute('aria-label', 'Story ' + (index + 1) + ' of ' + total);
    article.append(headline(story));
    const description = excerpt(story.preview?.description || story.excerpt, 190);
    if (description) article.append(element('p', 'clouds-description', description));
    const details = element('div', 'clouds-details');
    details.append(metadata(story));
    if (story.articleUrl) {
      const discussion = element('a', 'clouds-discussion', 'Discussion');
      discussion.href = 'https://news.ycombinator.com/item?id=' + encodeURIComponent(story.id);
      details.append(discussion);
    }
    article.append(details);
    return article;
  }

  app.render = (root, edition, { feed }) => {
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const canHover = matchMedia('(hover: hover)');
    const feedLabel = feed === 'new' ? 'Newest stories' : 'Top stories';
    let stories = edition?.stories.slice(0, 5) ?? [];
    let rankedAt = edition?.rankedAt ?? 0;
    let pending;
    let index = 0;
    let timer;
    let paused = reducedMotion.matches;
    let moving = false;

    const sky = generateSky();

    const brand = element('div', 'clouds-brand');
    brand.append(element('h1', '', 'Hacker News'), element('span', 'clouds-theme', 'Clouds'));
    const time = element('time', 'clouds-time');
    const date = element('time', 'clouds-date');
    const dateline = element('div', 'clouds-dateline');
    dateline.append(time, date);
    const header = element('header', 'clouds-header');
    header.append(brand, dateline);

    const stage = element('div', 'clouds-stage');
    const announcement = element('p', 'sr-only');
    announcement.setAttribute('aria-live', 'polite');
    const status = element('p', 'clouds-status');
    status.setAttribute('role', 'status');
    const position = element('span', 'clouds-position');
    position.setAttribute('aria-hidden', 'true');
    const caption = element('div', 'clouds-caption');
    caption.append(element('span', 'clouds-feed', feedLabel), position);
    const tracks = element('div', 'clouds-tracks');
    tracks.setAttribute('role', 'group');
    tracks.setAttribute('aria-label', 'Choose a story');
    const back = button('clouds-control clouds-back', 'Previous story');
    const play = button('clouds-control clouds-play', 'Pause rotation');
    const next = button('clouds-control clouds-next', 'Next story');
    const transport = element('div', 'clouds-transport');
    transport.append(back, play, next);
    const footer = element('footer', 'clouds-footer');
    footer.append(caption, tracks, transport, status);
    const carousel = element('section', 'clouds-carousel');
    carousel.setAttribute('aria-label', feedLabel);
    carousel.setAttribute('aria-roledescription', 'carousel');
    carousel.append(stage, footer, announcement);
    const page = element('div', 'clouds-page');
    page.append(header, carousel);
    root.replaceChildren(sky, page);

    function updateClock() {
      const now = new Date();
      const localTime = timeFormat.format(now);
      if (time.textContent !== localTime) {
        time.textContent = localTime;
        time.dateTime = [now.getHours(), now.getMinutes()]
          .map(part => String(part).padStart(2, '0')).join(':');
      }
      const localDate = dateFormat.format(now);
      if (date.textContent !== localDate) {
        date.textContent = localDate;
        date.dateTime = [now.getFullYear(), now.getMonth() + 1, now.getDate()]
          .map(part => String(part).padStart(2, '0')).join('-');
      }
      const message = stories.length && Date.now() / 1000 - rankedAt >= 180
        ? 'Last updated ' + timeFormat.format(rankedAt * 1000) : '';
      if (status.textContent !== message) status.textContent = message;
    }

    function updatePlay() {
      const label = paused ? 'Resume rotation' : 'Pause rotation';
      play.setAttribute('aria-label', label);
      play.title = label;
      play.dataset.paused = String(paused);
      sky.classList.toggle('clouds-still', paused || document.hidden);
    }

    function updateTransport() {
      transport.hidden = stories.length === 0 || (stories.length === 1 && !pending);
      back.disabled = stories.length < 2;
    }

    function showStory() {
      const story = stories[index];
      if (!story) {
        const waiting = element('p', 'clouds-empty', 'Waiting for Hacker News');
        waiting.setAttribute('role', 'status');
        stage.replaceChildren(waiting);
      } else {
        stage.replaceChildren(storyView(story, index, stories.length));
        const code = qrLink(story, 216);
        if (code) {
          code.className = 'clouds-story-qr';
          code.setAttribute('aria-label', 'Open current story: ' + story.title);
          stage.append(code);
        }
      }
      tracks.hidden = !story;
      updateTransport();
      caption.hidden = !story;
      position.textContent = story
        ? String(index + 1).padStart(2, '0') + ' / ' + String(stories.length).padStart(2, '0') : '';

      while (tracks.children.length > stories.length) tracks.lastElementChild.remove();
      stories.forEach((item, slot) => {
        let track = tracks.children[slot];
        if (!track) {
          track = button('clouds-track', '');
          track.addEventListener('click', () => goTo(slot, { manual: true }));
          tracks.append(track);
        }
        const label = 'Story ' + (slot + 1) + ' of ' + stories.length + ': ' + item.title;
        track.setAttribute('aria-label', label);
        track.title = item.title;
        track.setAttribute('aria-current', String(slot === index));
      });
    }

    function canRotate() {
      return !paused && !document.hidden && !stage.contains(document.activeElement)
        && !(canHover.matches && stage.querySelector('.clouds-story > :hover, .clouds-story-qr:hover'));
    }

    function schedule() {
      clearTimeout(timer);
      if (!moving && canRotate() && (stories.length > 1 || pending)) {
        timer = setTimeout(() => step(1), holdTime);
      }
    }

    async function goTo(target, { manual = false, direction = Math.sign(target - index), fresh = false } = {}) {
      if (moving || (!manual && !canRotate()) || (target === index && !fresh)) return;
      clearTimeout(timer);
      moving = true;

      const old = stage.firstElementChild;
      const animate = !reducedMotion.matches && old?.classList.contains('clouds-story');
      if (animate && !manual) {
        const departure = old.animate([
          { opacity: 1, transform: 'translate3d(0, 0, 0)' },
          { opacity: 0, transform: 'translate3d(-42px, -14px, 0)' },
        ], { duration: 460, easing: 'cubic-bezier(.5, 0, .8, .4)', fill: 'forwards' });
        await departure.finished;
        departure.cancel();
        if (!canRotate()) {
          moving = false;
          schedule();
          return;
        }
      }

      if (fresh) {
        stories = pending.stories.slice(0, 5);
        pending = undefined;
      }
      index = target;
      showStory();
      if (animate) {
        stage.firstElementChild.animate([
          { opacity: .25, transform: 'translate3d(' + direction * 44 + 'px, 16px, 0)' },
          { opacity: 1, transform: 'translate3d(0, 0, 0)' },
        ], { duration: 920, easing: 'cubic-bezier(.16, 1, .3, 1)' });
      }
      if (manual) announcement.textContent = tracks.children[index].getAttribute('aria-label');
      moving = false;
      schedule();
    }

    function step(direction, manual = false) {
      const fresh = direction === 1 && index === stories.length - 1 && Boolean(pending);
      const target = (index + direction + stories.length) % stories.length;
      goTo(target, { manual, direction, fresh });
    }

    const refreshUrl = new URL(location.href);
    refreshUrl.searchParams.set('format', 'edition');
    async function refresh() {
      try {
        const response = await fetch(refreshUrl, { signal: AbortSignal.timeout(20000) });
        if (!response.ok) return;
        const update = await response.json();
        if (!update?.stories.length || update.rankedAt <= rankedAt) return;
        rankedAt = update.rankedAt;
        if (stories.length) {
          pending = update;
          if (stories.length === 1) {
            updateTransport();
            schedule();
          }
        } else {
          stories = update.stories.slice(0, 5);
          showStory();
          schedule();
        }
        updateClock();
      } catch {
        // Keep the current edition if the refresh fails.
      } finally {
        setTimeout(refresh, stories.length ? 60000 : 15000);
      }
    }

    back.addEventListener('click', () => step(-1, true));
    next.addEventListener('click', () => step(1, true));
    play.addEventListener('click', () => {
      paused = !paused;
      updatePlay();
      schedule();
    });
    reducedMotion.addEventListener('change', event => {
      paused = event.matches;
      updatePlay();
      schedule();
    });
    for (const event of ['pointerover', 'pointerout', 'focusin', 'focusout']) {
      stage.addEventListener(event, () => requestAnimationFrame(schedule));
    }
    document.addEventListener('visibilitychange', () => {
      updatePlay();
      schedule();
    });
    showStory();
    updateClock();
    updatePlay();
    schedule();
    setInterval(updateClock, 1000);
    setTimeout(refresh, stories.length ? 60000 : 15000);
  };
})();
