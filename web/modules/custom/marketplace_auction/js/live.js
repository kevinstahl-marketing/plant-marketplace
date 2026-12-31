(function (Drupal, settings, once) {
  'use strict';

  const config = settings.auctionLive;
  const states = {
    open: Drupal.t('Accepting bids'),
    pending: Drupal.t('Bidding ended. Awaiting settlement.'),
    sold: Drupal.t('Sold'),
    unsold: Drupal.t('Ended without a sale'),
  };
  const positions = {
    leading: Drupal.t('You are leading.'),
    outbid: Drupal.t('You have been outbid.'),
    won: Drupal.t('You won this auction.'),
    lost: Drupal.t('Another bidder won.'),
  };
  const cards = () => Array.from(document.querySelectorAll('[data-live-auction]:not([data-final])'));
  const money = (cents) => (cents / 100).toFixed(2);
  let timer;
  let running = false;
  let failures = 0;
  let generation = 0;

  function write(node, value) {
    if (node && node.textContent !== value) node.textContent = value;
  }

  function part(card, name) {
    return card.querySelector('[data-part="' + name + '"]');
  }

  function update(card, result) {
    const id = card.dataset.liveAuction;
    const auction = result.auctions[id];
    const viewer = result.viewer[id] || {};
    const detail = card.dataset.detail === '1';
    const form = detail && document.querySelector('.marketplace-auction-bid-form');
    if (form) {
      form.querySelectorAll('[type="submit"]').forEach((button) => {
        if (!auction || auction.state !== 'open' || !viewer.bidAccess) button.disabled = true;
      });
    }
    write(part(card, 'connection'), '');
    if (!auction) {
      write(part(card, 'status'), Drupal.t('Listing unavailable. Refresh the page.'));
      write(part(card, 'clock'), '');
      write(part(card, 'position'), '');
      card.dataset.final = '1';
      return;
    }
    const open = auction.state === 'open';
    const summary = Drupal.t('Current price USD @price · Total bids: @count', {
      '@price': money(auction.price), '@count': auction.bids,
    });
    if (detail) write(part(card, 'summary'), summary);
    const row = card.closest('tr');
    if (row) {
      write(row.querySelector('[data-live-price]'), 'USD ' + money(auction.price));
      write(row.querySelector('[data-live-position]'), positions[viewer.position] || states[auction.state]);
    }
    write(part(card, 'status'), states[auction.state]);
    write(part(card, 'end'), (auction.extensions ? Drupal.t('Extended · ') : '') +
      (open ? Drupal.t('Ends ') : Drupal.t('Ended ')) + new Date(auction.ends * 1000).toLocaleString());
    const position = part(card, 'position');
    if (!row || !row.querySelector('[data-live-position]')) {
      write(position, positions[viewer.position] || '');
    }
    if (viewer.wins) {
      const link = document.createElement('a');
      link.href = viewer.wins;
      link.textContent = Drupal.t('My auction wins');
      card.append(link);
    }
    if (form && open) {
      const input = form.querySelector('input[name="amount"]');
      if (input) {
        const floor = Number(input.dataset.privateFloor || 0);
        const min = floor && viewer.position === 'leading' ? floor : Math.max(floor, auction.minimum);
        input.min = money(min);
        write(form.querySelector('[data-live-minimum]'), Drupal.t('Minimum acceptable amount: $@amount', {'@amount': input.min}));
      }
    }
    card.dataset.deadline = open ? performance.now() + (auction.ends - result.now) * 1000 : 0;
    if (!open) write(part(card, 'clock'), '');
    if (['sold', 'unsold'].includes(auction.state)) card.dataset.final = '1';
  }

  function schedule(delay) {
    clearTimeout(timer);
    if (!document.hidden && cards().length) timer = setTimeout(refresh, delay);
  }

  async function refresh() {
    const nodes = cards();
    if (running || document.hidden || !nodes.length) return;
    running = true;
    const version = generation;
    let delay = config.interval * 1000;
    const ids = [...new Set(nodes.map((card) => card.dataset.liveAuction))];
    try {
      while (ids.length) {
        const url = new URL(config.url, location.href);
        url.searchParams.set('ids', ids.splice(0, 50).join(','));
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        let data;
        try {
          const response = await fetch(url, {cache: 'no-store', signal: controller.signal});
          if (!response.ok) throw new Error('Unavailable');
          data = await response.json();
        }
        finally {
          clearTimeout(timeout);
        }
        if (version !== generation) return;
        const batch = new Set(url.searchParams.get('ids').split(','));
        nodes.filter((card) => batch.has(card.dataset.liveAuction)).forEach((card) => update(card, data));
        Object.values(data.auctions).forEach((auction) => {
          if (auction.state === 'open' && auction.ends - data.now <= 120) delay = 5000;
        });
      }
      failures = 0;
    }
    catch {
      delay = Math.min(120000, 5000 * 2 ** Math.min(++failures, 5));
      nodes.forEach((card) => write(part(card, 'connection'), Drupal.t('Updates interrupted. Retrying automatically.')));
    }
    finally {
      running = false;
      schedule(version !== generation ? 0 : delay);
    }
  }

  Drupal.behaviors.marketplaceLive = {
    attach(context) {
      if (once('auction-live', '[data-live-auction]', context).length) schedule(0);
    },
  };
  document.addEventListener('visibilitychange', () => {
    generation++;
    schedule(0);
  });
  setInterval(() => {
    if (document.hidden) return;
    cards().forEach((card) => {
      const end = Number(card.dataset.deadline);
      if (!end) return;
      const seconds = Math.ceil((end - performance.now()) / 1000);
      if (seconds <= 0) {
        card.dataset.deadline = 0;
        write(part(card, 'clock'), Drupal.t('Checking closing time…'));
        schedule(0);
        return;
      }
      const clock = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
        .map((value) => String(value).padStart(2, '0')).join(':');
      write(part(card, 'clock'), Drupal.t('@clock remaining', {'@clock': clock}));
    });
  }, 1000);
})(Drupal, drupalSettings, once);
