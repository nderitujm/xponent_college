
<style>
#xponent-preloader {
    position: fixed;
    inset: 0;
    z-index: 999999;
    display: flex;
    align-items: center;
    justify-content: center;
    background: radial-gradient(circle at center, #142b49 0%, #071426 65%, #030914 100%);
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
    transition: opacity .35s ease, visibility .35s ease;
}

#xponent-preloader.active {
    opacity: 1;
    visibility: visible;
    pointer-events: all;
}

.xp-loader-content {
    text-align: center;
    color: #fff;
    font-family: Arial, sans-serif;
    padding: 20px;
}

.xp-loader-animation {
    width: 105px;
    height: 105px;
    position: relative;
    margin: 0 auto 25px;
}

.xp-loader-ring {
    position: absolute;
    inset: 0;
    border: 4px solid rgba(255, 255, 255, .12);
    border-top: 4px solid #d6ad55;
    border-right: 4px solid #d6ad55;
    border-radius: 50%;
    animation: xpSpin 1.3s linear infinite;
}

.xp-loader-inner {
    position: absolute;
    inset: 13px;
    border: 3px solid rgba(214, 173, 85, .2);
    border-bottom: 3px solid #fff;
    border-radius: 50%;
    animation: xpSpinReverse 1.8s linear infinite;
}

.xp-loader-orbit {
    position: absolute;
    width: 13px;
    height: 13px;
    background: #d6ad55;
    border-radius: 50%;
    top: -5px;
    left: 45px;
    box-shadow: 0 0 15px #d6ad55;
}

.xp-loader-brand {
    font-size: 22px;
    font-weight: 800;
    letter-spacing: 2px;
    line-height: 1.5;
    color: #fff;
    margin-bottom: 7px;
}

.xp-loader-brand span {
    color: #d6ad55;
}

.xp-loader-subtitle {
    font-size: 11px;
    letter-spacing: 3px;
    color: #d6ad55;
    margin-bottom: 23px;
}

.xp-loader-text {
    font-size: 12px;
    letter-spacing: 2px;
    color: rgba(255,255,255,.75);
    animation: xpPulse 1.5s ease-in-out infinite;
}

@keyframes xpSpin {
    to { transform: rotate(360deg); }
}

@keyframes xpSpinReverse {
    to { transform: rotate(-360deg); }
}

@keyframes xpPulse {
    0%, 100% { opacity: .45; }
    50% { opacity: 1; }
}

@media (max-width: 480px) {
    .xp-loader-brand {
        font-size: 18px;
        letter-spacing: 1px;
    }

    .xp-loader-animation {
        width: 90px;
        height: 90px;
    }

    .xp-loader-orbit {
        left: 38px;
    }

    .xp-loader-subtitle {
        font-size: 9px;
        letter-spacing: 2px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .xp-loader-ring,
    .xp-loader-inner,
    .xp-loader-text {
        animation: none;
    }
}
</style>

<div id="xponent-preloader">
    <div class="xp-loader-content">

        <div class="xp-loader-animation">
            <div class="xp-loader-ring"></div>
            <div class="xp-loader-inner"></div>
            <div class="xp-loader-orbit"></div>
        </div>

        <div class="xp-loader-brand">
            XPONENT <span>TECHNICAL</span>
        </div>

        <div class="xp-loader-subtitle">
            TRAINING COLLEGE
        </div>

        <div class="xp-loader-text">
            PLEASE WAIT...
        </div>

    </div>
</div>

<script>
(function () {

    const preloader = document.getElementById('xponent-preloader');

    if (!preloader) return;

    let hideTimer = null;

    function showPreloader() {
        clearTimeout(hideTimer);
        preloader.classList.add('active');
    }

    function hidePreloader() {
        clearTimeout(hideTimer);
        preloader.classList.remove('active');
    }

    function isSamePageAnchor(link) {

        if (!link.hash) return false;

        try {

            const current = new URL(window.location.href);
            const target = new URL(link.href, window.location.href);

            return current.origin === target.origin &&
                   current.pathname === target.pathname &&
                   current.search === target.search &&
                   current.hash !== target.hash;

        } catch (error) {
            return false;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Identify downloads and document previews
    |--------------------------------------------------------------------------
    */

    function isDocumentAction(control) {

        if (
            control.hasAttribute('download') ||
            control.hasAttribute('data-no-preloader') ||
            control.hasAttribute('data-download') ||
            control.hasAttribute('data-preview')
        ) {
            return true;
        }

        const href = control.getAttribute('href') || '';

        // Existing application document downloads.
        if (
            /download_application_document\.php/i.test(href) ||
            /application_document\.php/i.test(href)
        ) {
            return true;
        }

        // Student learning material downloads.
        if (
            /download_learning_material\.php/i.test(href)
        ) {
            return true;
        }

        // Other direct document and image links.
        if (/\.(pdf|jpg|jpeg|png|gif|webp)(\?.*)?$/i.test(href)) {
            return true;
        }

        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | Handle clicks
    |--------------------------------------------------------------------------
    */

    document.addEventListener('click', function (event) {

        const target = event.target;

        const control = target instanceof Element
            ? target.closest(
                'a, button, input[type="button"], input[type="submit"], input[type="image"], [role="button"], [data-loading]'
            )
            : null;

        if (!control) return;

        if (
            control.hasAttribute('disabled') ||
            control.getAttribute('aria-disabled') === 'true'
        ) {
            return;
        }

        // Never show the preloader for document downloads.
        if (isDocumentAction(control)) return;

        if (control.tagName === 'A') {

            if (
                control.target === '_blank' ||
                event.ctrlKey ||
                event.metaKey ||
                event.shiftKey ||
                event.altKey ||
                isSamePageAnchor(control)
            ) {
                return;
            }

            const href = control.getAttribute('href');

            if (
                !href ||
                href.startsWith('#') ||
                href.startsWith('javascript:') ||
                href.startsWith('mailto:') ||
                href.startsWith('tel:')
            ) {
                return;
            }

            try {

                const url = new URL(control.href, window.location.href);

                if (
                    url.origin === window.location.origin &&
                    (url.protocol === 'http:' || url.protocol === 'https:')
                ) {
                    showPreloader();
                }

            } catch (error) {
                return;
            }

            return;
        }

        const isSubmitButton =
            (control.tagName === 'BUTTON' && control.type === 'submit') ||
            control.type === 'submit' ||
            control.type === 'image';

        if (isSubmitButton) return;

        showPreloader();

        hideTimer = setTimeout(hidePreloader, 1200);

    });

    /*
    |--------------------------------------------------------------------------
    | Handle form submissions
    |--------------------------------------------------------------------------
    */

    document.addEventListener('submit', function (event) {

        if (event.defaultPrevented) return;

        const form = event.target;

        if (
            form.hasAttribute('data-no-preloader') ||
            (form.target && form.target.toLowerCase() !== '_self')
        ) {
            return;
        }

        showPreloader();

    });

    /*
    |--------------------------------------------------------------------------
    | Hide preloader when page is ready
    |--------------------------------------------------------------------------
    */

    if (document.readyState === 'loading') {

        document.addEventListener('DOMContentLoaded', hidePreloader, {
            once: true
        });

    } else {

        hidePreloader();

    }

    window.addEventListener('pageshow', hidePreloader);

    /*
    |--------------------------------------------------------------------------
    | Public preloader controls
    |--------------------------------------------------------------------------
    */

    window.xponentPreloader = {
        show: showPreloader,
        hide: hidePreloader
    };

})();
</script>
