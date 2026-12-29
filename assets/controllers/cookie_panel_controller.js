import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ["panel"];

    static values = {
        googleTagId: String,
        facebookPixelId: String,
        privatePages: String,
    }

    initialize() {
        this.leaveForPrivatePage = this.leaveForPrivatePage.bind(this);
    }

    connect() {
        this.checkConsent();
        document.addEventListener("turbo:load", () => {
            this.checkConsent();
            this.loadRetargetingScript();
        });
        document.addEventListener("turbo:before-visit", this.leaveForPrivatePage);
        document.addEventListener("turbo:visit", this.leaveForPrivatePage);
    }

    disconnect() {
        document.removeEventListener("turbo:before-visit", this.leaveForPrivatePage);
        document.removeEventListener("turbo:visit", this.leaveForPrivatePage);
    }

    // Turbo keeps loaded scripts when it changes the page. Pages with passwords and personal data are without the tracking
    // ones, so the browser itself has to open them (turbo:visit = only the back and forward buttons, the address is changed then).
    leaveForPrivatePage(event) {
        const url = new URL(event.detail.url);
        if (!this.hasPrivatePagesValue || !new RegExp(this.privatePagesValue).test(url.pathname)) {
            return;
        }

        if (event.type === 'turbo:before-visit') {
            event.preventDefault();
            window.location.assign(url);
        } else if (event.detail.action === 'restore') {
            window.location.reload();
        }
    }

    // The listener of turbo:load above stays also after the page is replaced
    isPrivatePage() {
        return !document.body.hasAttribute('data-cookie-panel-google-tag-id-value');
    }

    checkConsent() {
        const consent = localStorage.getItem('trackingConsent');

        if (consent === null) {
            this.panelTarget.classList.remove('hidden');  // Show consent panel if no consent is stored
        } else if (consent === 'accepted') {
            this.loadTrackingScripts();  // Load scripts if consent was accepted
        }
        // If consent was rejected, the panel stays hidden
    }

    accept(event) {
        event.preventDefault();
        localStorage.setItem('trackingConsent', 'accepted');
        this.panelTarget.classList.add('hidden');  // Hide consent panel
        this.loadTrackingScripts();
    }

    reject(event) {
        event.preventDefault();
        localStorage.setItem('trackingConsent', 'rejected');
        this.panelTarget.classList.add('hidden'); // Hide consent panel
    }

    reopen(event) {
        event.preventDefault();
        this.panelTarget.classList.remove('hidden');
    }

    loadTrackingScripts() {
        // The ids are in the page only with TRACKING_ENABLED
        if (this.hasGoogleTagIdValue && !this.isPrivatePage() && !this.isTrackingLoaded()) {
            // Load Google Tag Manager
            const gtmScript = document.createElement('script');
            gtmScript.src = `https://www.googletagmanager.com/gtag/js?id=${this.googleTagIdValue}`;
            gtmScript.async = true;
            document.head.appendChild(gtmScript);

            const gtmConfig = document.createElement('script');
            gtmConfig.innerHTML = `
                window.dataLayer = window.dataLayer || [];
                function gtag(){ dataLayer.push(arguments); }
                gtag('js', new Date());
                gtag('config', '${this.googleTagIdValue}');
            `;
            document.head.appendChild(gtmConfig);

            // Load Facebook Pixel
            const fbScript = document.createElement('script');
            fbScript.innerHTML = `
                !function(f,b,e,v,n,t,s)
                { if(f.fbq)return;n=f.fbq=function(){ n.callMethod?
                    n.callMethod.apply(n,arguments):n.queue.push(arguments) };
                    if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
                    n.queue=[];t=b.createElement(e);t.async=!0;
                    t.src=v;s=b.getElementsByTagName(e)[0];
                    s.parentNode.insertBefore(t,s)}(window,document,'script',
                    'https://connect.facebook.net/en_US/fbevents.js');
                fbq('init', '${this.facebookPixelIdValue}');
                fbq('track', 'PageView');
            `;
            document.head.appendChild(fbScript);
        }
    }

    loadRetargetingScript() {
        if (!this.hasGoogleTagIdValue || this.isPrivatePage()) {
            return;
        }

        const script = document.createElement('script');
        script.src = "https://c.seznam.cz/js/rc.js";
        script.async = true;
        script.onload = () => {
            const retargetingConsent = localStorage.getItem('trackingConsent');
            var retargetingConf = {
                rtgId: 1544216,
                consent: retargetingConsent === 'accepted' ? 1 : (retargetingConsent === 'rejected' ? 0 : null)
            };
            if (window.rc && typeof window.rc.retargetingHit === 'function') {
                window.rc.retargetingHit(retargetingConf);
            }
        };
        document.head.appendChild(script);
    }

    isTrackingLoaded() {
        // Check if Google Tag Manager or Facebook Pixel scripts are already loaded
        return !!document.querySelector(`script[src*='gtag/js?id=${this.googleTagIdValue}']`) ||
            !!document.querySelector(`script[src*='fbevents.js']`);
    }
}
