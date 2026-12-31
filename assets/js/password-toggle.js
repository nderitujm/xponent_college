document.addEventListener('DOMContentLoaded', function () {

    document.querySelectorAll('input[type="password"]').forEach(function (input) {

        // Avoid adding the eye twice
        if (input.parentElement.classList.contains('password-wrapper')) {
            return;
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'password-wrapper';

        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'password-toggle';
        toggle.setAttribute('aria-label', 'Show password');
        toggle.innerHTML = `
            <svg class="eye-icon" viewBox="0 0 24 24"
                 width="20" height="20" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/>
                <circle cx="12" cy="12" r="3"/>
            </svg>
        `;

        wrapper.appendChild(toggle);

        toggle.addEventListener('click', function () {

            const showing = input.type === 'text';

            input.type = showing ? 'password' : 'text';

            toggle.setAttribute(
                'aria-label',
                showing ? 'Show password' : 'Hide password'
            );

            toggle.innerHTML = showing
                ? `<svg viewBox="0 0 24 24" width="20" height="20"
                     fill="none" stroke="currentColor" stroke-width="2">
                     <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/>
                     <circle cx="12" cy="12" r="3"/>
                   </svg>`
                : `<svg viewBox="0 0 24 24" width="20" height="20"
                     fill="none" stroke="currentColor" stroke-width="2">
                     <path d="M3 3l18 18"/>
                     <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                     <path d="M9.9 5.2A11 11 0 0 1 12 5c6.5 0 10 7 10 7a15 15 0 0 1-3 3.8"/>
                     <path d="M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7c1.4 0 2.7-.3 3.8-.8"/>
                   </svg>`;
        });

    });

});