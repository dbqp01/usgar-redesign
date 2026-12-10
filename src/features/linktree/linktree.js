// Linktree (/linktree): booking links with tonight's dates, Cusco clock,
// the website's hero film chained in parts, and the one statement scrub.
// Plain JS on purpose: it is the approved prototype's script, DOM-only.
import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import { buildBookingMessage, nightsBetween, whatsappUrl } from './whatsappBooking';

// Only hide the bars when this module actually runs: if the chunk fails, the
// nav stays visible instead of hidden forever (progressive enhancement).
document.documentElement.classList.add('js');

  (function () {
    // Cusco is UTC-5 all year: "tonight" is tonight there, not on the visitor's clock.
    var ahead = function (days) { return new Date(Date.now() + days * 86400000); };
    var isoFmt = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Lima', year: 'numeric', month: '2-digit', day: '2-digit' });
    var labelFmt = new Intl.DateTimeFormat('en-GB', { timeZone: 'America/Lima', weekday: 'short', day: 'numeric', month: 'short' });
    var today = isoFmt.format(ahead(0));
    var tomorrow = isoFmt.format(ahead(1));

    // dates on the booking links and the quick bar
    document.querySelectorAll('[data-book]').forEach(function (a) {
      var url = new URL('/book/', window.location.origin);
      url.searchParams.set('checkin', today);
      url.searchParams.set('checkout', tomorrow);
      url.searchParams.set('guests', '2');
      if (a.dataset.room) url.searchParams.set('roomType', a.dataset.room);
      a.href = url.pathname + url.search;
    });
    var tn = document.querySelector('[data-tonight]');
    var tm = document.querySelector('[data-tomorrow]');
    if (tn) tn.textContent = labelFmt.format(ahead(0));
    if (tm) tm.textContent = labelFmt.format(ahead(1));

    // Cusco clock
    var clock = document.querySelector('[data-clock]');
    if (clock) {
      var out = clock.querySelector('b');
      var fmt = null;
      try { fmt = new Intl.DateTimeFormat('en-GB', { timeZone: 'America/Lima', hour: '2-digit', minute: '2-digit', hour12: false }); } catch (err) { fmt = null; }
      if (!fmt) clock.hidden = true;
      else {
        var tick = function () { out.textContent = fmt.format(new Date()); };
        tick();
        setInterval(tick, 1000);
      }
    }

    // headline, word by word
    var h1 = document.querySelector('.hero__text h1');
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    var G = !reduce.matches;
    if (G) { gsap.registerPlugin(ScrollTrigger); document.documentElement.classList.add('gsap'); }
    if (h1 && !reduce.matches) {
      var words = h1.textContent.trim().split(/\s+/);
      h1.textContent = '';
      words.forEach(function (w, i) {
        var span = document.createElement('span');
        span.className = 'w';
        span.style.setProperty('--i', i);
        span.textContent = w;
        h1.appendChild(span);
        h1.appendChild(document.createTextNode(' '));
      });
    }
    // the hero entrance is CSS (e-rise on the row as a whole): GSAP writing a
    // transform to .btn fights its own press transition and can strand it at y=20

    // the statement lights up as it crosses the screen
    var statement = document.querySelector('[data-statement]');
    var stWords = [];
    if (statement && !reduce.matches) {
      var parts = statement.textContent.trim().split(/\s+/);
      statement.textContent = '';
      parts.forEach(function (w, i) {
        var span = document.createElement('span');
        span.className = 'w';
        span.textContent = w;
        statement.appendChild(span);
        if (i < parts.length - 1) statement.appendChild(document.createTextNode(' '));
      });
      stWords = Array.prototype.slice.call(statement.querySelectorAll('.w'));
    }

    if (G) {
      // the statement lights word by word; everything else is CSS or not there
      if (stWords.length) {
        gsap.to(stWords, { opacity: 1, stagger: 0.1, ease: 'none', scrollTrigger: { trigger: statement, start: 'top 85%', end: 'bottom 45%', scrub: true } });
        stWords = [];
      }
      window.addEventListener('load', function () { ScrollTrigger.refresh(); });
    }

    // one scroll pass: progress and the statement fallback
    var bar = document.querySelector('[data-progress]');
    var ticking = false;
    function frame() {
      ticking = false;
      var y = window.scrollY;
      var vh = window.innerHeight;
      var max = document.documentElement.scrollHeight - vh;
      if (bar) bar.style.transform = 'scaleX(' + (max > 0 ? Math.min(y / max, 1) : 0) + ')';
      if (stWords.length) {
        var rect = statement.getBoundingClientRect();
        var p = Math.min(Math.max((vh * 0.86 - rect.top) / (vh * 0.62), 0), 1);
        var shown = Math.round(p * stWords.length);
        for (var i = 0; i < stWords.length; i++) {
          stWords[i].style.opacity = i <= shown ? '1' : '0.45';
        }
      }
    }
    function onScroll() { if (!ticking) { ticking = true; requestAnimationFrame(frame); } }
    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onScroll);
    frame();

    // the bar: the hero stays chrome-free; the bar slides in with the content
    var nav = document.querySelector('[data-bar]');
    var mbar = document.querySelector('.mbar');
    var hero = document.querySelector('.hero');
    function setNav(show) {
      if (nav) { nav.classList.toggle('is-shown', show); nav.inert = !show; }
      if (mbar) { mbar.classList.toggle('is-shown', show); mbar.inert = !show; }
    }
    if (hero && 'IntersectionObserver' in window) {
      new IntersectionObserver(function (entries) {
        setNav(!entries[0].isIntersecting);
      }, { threshold: 0 }).observe(hero);
    } else {
      setNav(true);
    }

    // the loop: pause off screen and when asked; never on hover
    var video = document.querySelector('[data-loop]');
    var toggle = document.querySelector('[data-loop-toggle]');
    var userPaused = false;
    function sync() {
      if (!video || !toggle) return;
      var playing = !video.paused && !video.ended;
      toggle.textContent = playing ? 'Pause film' : 'Play film';
      toggle.setAttribute('aria-pressed', String(!playing));
    }
    function pause() { if (video && !video.paused) { video.pause(); sync(); } }
    function play() { if (video && !userPaused && !reduce.matches && video.paused) { video.play().catch(function () {}); sync(); } }
    if (video) {
      var parts = JSON.parse(video.dataset.parts);
      var list = window.matchMedia('(max-width: 60rem)').matches ? parts.mobile : parts.desktop;
      var part = 0;
      var partEnd = 0;
      var switching = false;
      var wipe = document.querySelector('[data-wipe]');
      // part 2's last shot is a pink floral reception wall, off-palette behind
      // the headline: the loop stops before it and pauses there, so not one
      // pink frame can leak through under the wipe
      var ends = { '/videos/hero-2.mp4': 17.6, '/videos/hero-mobile-2.mp4': 17.6 };
      function setPart(i) {
        part = i % list.length;
        video.src = list[part];
        partEnd = ends[list[part]] || 0;
      }
      function advance() {
        if (switching) return;
        switching = true;
        var next = function () { setPart(part + 1); switching = false; video.play().catch(function () {}); };
        if (!G || !wipe) { next(); return; }
        // the wipe is a CSS animation and the swap runs on a timer: a throttled
        // tab can strand neither mid-state
        wipe.classList.remove('is-wiping');
        void wipe.offsetWidth;
        wipe.classList.add('is-wiping');
        setTimeout(next, 560);
      }
      setPart(0);
      video.addEventListener('ended', advance);
      video.addEventListener('timeupdate', function () {
        if (partEnd && video.currentTime >= partEnd) { partEnd = 0; video.pause(); advance(); }
      });
    }
    if (video && toggle) {
      if (reduce.matches) { video.removeAttribute('autoplay'); video.pause(); }
      else { video.play().catch(function () {}); }
      toggle.addEventListener('click', function () {
        if (video.paused) { userPaused = false; video.play().catch(function () {}); }
        else { userPaused = true; video.pause(); }
        sync();
      });
      if ('IntersectionObserver' in window) {
        new IntersectionObserver(function (entries) {
          entries.forEach(function (e) { if (e.isIntersecting) play(); else pause(); });
        }, { threshold: 0.1 }).observe(video);
      }
      video.addEventListener('play', sync);
      video.addEventListener('pause', sync);
      sync();
    }

    // quick booking: [data-quick] links open the dialog; the form becomes a WhatsApp message
    var qb = document.querySelector('[data-qb]');
    var form = document.querySelector('[data-qb-form]');
    if (qb && form && typeof qb.showModal === 'function') {
      var f = form.elements;
      var nightsOut = form.querySelector('[data-qb-nights]');
      f.checkin.min = today;
      var check = function () {
        if (f.checkin.value) f.checkout.min = f.checkin.value;
        var n = nightsBetween(f.checkin.value, f.checkout.value);
        f.checkout.setCustomValidity(n > 0 ? '' : 'Check-out must be after check-in.');
        nightsOut.textContent = n > 0 ? n + (n === 1 ? ' night' : ' nights') : '';
        var max = Number(f.room.selectedOptions[0].dataset.max);
        var guests = Number(f.adults.value) + Number(f.children.value);
        f.children.setCustomValidity(guests > max ? 'This room sleeps ' + max + '.' : '');
      };
      form.addEventListener('input', check);
      document.querySelectorAll('[data-quick]').forEach(function (a) {
        a.addEventListener('click', function (e) {
          e.preventDefault();
          f.room.value = a.dataset.quick;
          if (!f.checkin.value || f.checkin.value < today) { f.checkin.value = today; f.checkout.value = tomorrow; }
          check();
          qb.showModal();
        });
      });
      qb.querySelector('[data-qb-close]').addEventListener('click', function () { qb.close(); });
      qb.addEventListener('click', function (e) { if (e.target === qb) qb.close(); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        check();
        if (!form.reportValidity()) return;
        var text = buildBookingMessage({
          room: f.room.value ? f.room.selectedOptions[0].dataset.name : '',
          checkin: f.checkin.value, checkout: f.checkout.value,
          adults: Number(f.adults.value), children: Number(f.children.value),
          name: f.name.value, phone: f.phone.value, email: f.email.value,
        });
        window.open(whatsappUrl(qb.dataset.wa, text), '_blank', 'noopener');
        qb.close();
      });
    }
  })();
