(() => {
  const analyticsScript = document.createElement('script');
  analyticsScript.async = true;
  analyticsScript.src = 'https://www.googletagmanager.com/gtag/js?id=G-3DCFHMH99W';
  document.head.appendChild(analyticsScript);

  window.dataLayer = window.dataLayer || [];
  window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
  window.gtag('js', new Date());
  window.gtag('config', 'G-3DCFHMH99W');

  const loadSharedLayout = async () => {
    const headerTarget = document.querySelector('#site-header');
    const footerTarget = document.querySelector('#site-footer');

    // PHP pages include the shared layout server-side. Keep the old placeholder
    // fallback so a partially migrated page still renders during deployment.
    if (headerTarget || footerTarget) {
      try {
        const [headerResponse, footerResponse] = await Promise.all([
          fetch('/header.php'),
          fetch('/footer.php')
        ]);
        if (!headerResponse.ok || !footerResponse.ok) throw new Error('Shared layout files could not be loaded.');
        if (headerTarget) headerTarget.outerHTML = await headerResponse.text();
        if (footerTarget) footerTarget.outerHTML = await footerResponse.text();
      } catch (error) {
        console.error(error);
      }
    }

    const path = window.location.pathname.toLowerCase();
    let section = '';
    if (path.includes('aurora-entertainment') || path.includes('aurora-tiki')) section = 'entertainment';
    else if (path.includes('aurora-realms') || path.includes('aurora-estates') || path.includes('starlight-estates')) section = 'realms';
    else if (path.includes('aurora-nexus.php')) section = 'nexus';
    else if (path.includes('grids.php')) section = 'grids';
    else if (path.includes('/gallery/')) section = 'gallery';
    else if (path.includes('/commercial/')) section = 'shopping';
    else if (path.includes('about-aurora')) section = 'about';
    else if (path.includes('contact')) section = 'contact';

    if (section) document.querySelector(`[data-section="${section}"]`)?.classList.add('active');

    const toggle = document.querySelector('.menu-toggle');
    const menu = document.querySelector('#main-menu');
    if (toggle && menu) {
      toggle.addEventListener('click', () => {
        const open = menu.classList.toggle('open');
        toggle.setAttribute('aria-expanded', String(open));
      });
    }
  };

  const setupCarousel = () => {
    const slides = document.querySelector('.slides');
    if (!slides) return;
    const move = direction => slides.scrollBy({ left: direction * slides.clientWidth * .8, behavior: 'smooth' });
    document.querySelector('.previous')?.addEventListener('click', () => move(-1));
    document.querySelector('.next')?.addEventListener('click', () => move(1));
  };

  loadSharedLayout();
  setupCarousel();
})();

/* Aurora cookie consent */
document.addEventListener('DOMContentLoaded', () => {
  const banner = document.getElementById('cookie-consent');
  if (!banner) return;

  const cookieName = 'aurora_cookie_consent';

  const getCookie = (name) => {
    const prefix = `${encodeURIComponent(name)}=`;
    return document.cookie
      .split(';')
      .map(part => part.trim())
      .find(part => part.startsWith(prefix))
      ?.slice(prefix.length) || null;
  };

  const setConsentCookie = (value) => {
    const maxAge = 60 * 60 * 24 * 365;
    document.cookie = `${encodeURIComponent(cookieName)}=${encodeURIComponent(value)}; Path=/; Max-Age=${maxAge}; SameSite=Lax`;
  };

  const choice = decodeURIComponent(getCookie(cookieName) || '');

  if (choice === 'accepted') {
    document.documentElement.dataset.cookieConsent = 'accepted';
  } else {
    banner.hidden = false;
  }

  banner.querySelectorAll('[data-cookie-choice]').forEach((button) => {
    button.addEventListener('click', () => {
      const selected = button.getAttribute('data-cookie-choice');

      if (selected === 'accepted') {
        setConsentCookie('accepted');
        document.documentElement.dataset.cookieConsent = 'accepted';
      } else {
        delete document.documentElement.dataset.cookieConsent;
      }

      banner.hidden = true;

      window.dispatchEvent(new CustomEvent('aurora-cookie-consent', {
        detail: { choice: selected }
      }));
    });
  });
});

