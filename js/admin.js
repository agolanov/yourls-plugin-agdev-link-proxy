(function () {
    function toHex(bytes) {
        var hex = '';
        for (var i = 0; i < bytes.length; i++) {
            var h = bytes[i].toString(16);
            hex += h.length === 1 ? '0' + h : h;
        }
        return hex;
    }

    function generateSecret() {
        if (window.crypto && window.crypto.getRandomValues) {
            var bytes = new Uint8Array(32);
            window.crypto.getRandomValues(bytes);
            return toHex(bytes);
        }

        var fallback = '';
        for (var i = 0; i < 64; i++) {
            fallback += Math.floor(Math.random() * 16).toString(16);
        }
        return fallback;
    }

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();

            try {
                document.execCommand('copy');
                resolve();
            } catch (e) {
                reject(e);
            } finally {
                document.body.removeChild(ta);
            }
        });
    }

    var btn = document.getElementById('agdev_lp_generate_secret');
    var clearBtn = document.getElementById('agdev_lp_clear_secret');
    var input = document.getElementById('agdev_lp_shared_secret');
    if (btn && input) {
        btn.addEventListener('click', function () {
            input.value = generateSecret();
            input.focus();
        });
    }

    if (clearBtn && input) {
        clearBtn.addEventListener('click', function () {
            input.value = '';
            input.focus();
        });
    }

    var apacheInput = document.getElementById('agdev_lp_apache_secret');
    var apacheCopyBtn = document.getElementById('agdev_lp_copy_apache_secret');
    if (apacheCopyBtn && apacheInput) {
        var updateApacheCopy = function () {
            apacheCopyBtn.disabled = apacheInput.value.trim() === '';
        };
        updateApacheCopy();
        apacheCopyBtn.addEventListener('click', function () {
            copyText(apacheInput.value).then(function () {
                var orig = apacheCopyBtn.value;
                apacheCopyBtn.value = 'Copied!';
                setTimeout(function () {
                    apacheCopyBtn.value = orig;
                }, 1500);
            });
        });
    }

    var sharedCopyBtn = document.getElementById('agdev_lp_copy_shared_secret');
    if (sharedCopyBtn && input) {
        var updateSharedCopy = function () {
            sharedCopyBtn.disabled = input.value.trim() === '';
        };
        updateSharedCopy();
        input.addEventListener('input', updateSharedCopy);
        if (btn) {
            btn.addEventListener('click', updateSharedCopy);
        }
        if (clearBtn) {
            clearBtn.addEventListener('click', updateSharedCopy);
        }
        sharedCopyBtn.addEventListener('click', function () {
            copyText(input.value).then(function () {
                var orig = sharedCopyBtn.value;
                sharedCopyBtn.value = 'Copied!';
                setTimeout(function () {
                    sharedCopyBtn.value = orig;
                }, 1500);
            });
        });
    }

    var headers = document.querySelectorAll('.agdev-lp-code-header');
    headers.forEach(function (header) {
        header.addEventListener('click', function () {
            var toggle = header.querySelector('.agdev-lp-toggle');
            if (!toggle) {
                return;
            }

            var targetId = toggle.getAttribute('data-target');
            var pre = document.getElementById(targetId);
            if (!pre) {
                return;
            }

            var expanded = toggle.getAttribute('aria-expanded') === 'true';
            var icon = toggle.querySelector('.agdev-lp-toggle-icon');
            if (expanded) {
                pre.style.display = 'none';
                toggle.setAttribute('aria-expanded', 'false');
                if (icon) {
                    icon.innerHTML = '&#9654;';
                }
            } else {
                pre.style.display = '';
                toggle.setAttribute('aria-expanded', 'true');
                if (icon) {
                    icon.innerHTML = '&#9660;';
                }
            }
        });
    });

    var copyButtons = document.querySelectorAll('.agdev-lp-copy');
    copyButtons.forEach(function (button) {
        button.addEventListener('click', function (e) {
            e.stopPropagation();
            var targetId = button.getAttribute('data-target');
            var target = document.getElementById(targetId);
            if (!target) {
                return;
            }

            copyText(target.textContent).then(function () {
                var label = button.querySelector('span');
                button.classList.add('copied');
                if (label) {
                    label.textContent = 'Copied';
                }
                setTimeout(function () {
                    button.classList.remove('copied');
                    if (label) {
                        label.textContent = 'Copy';
                    }
                }, 1500);
            });
        });
    });
})();

