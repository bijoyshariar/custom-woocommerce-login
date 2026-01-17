/*
 * Initializes Google Places Autocomplete on the address line input and populates
 * other address fields when a place is selected.
 */

document.addEventListener('DOMContentLoaded', function () {
    if (typeof google !== 'undefined' && google.maps && google.maps.places) {
        // Build options from localised data. Without these, Autocomplete returns all possible predictions.
        var options = {};
        if (typeof wcCustomLoginAutocomplete !== 'undefined') {
            if (Array.isArray(wcCustomLoginAutocomplete.countries) && wcCustomLoginAutocomplete.countries.length > 0) {
                options.componentRestrictions = { country: wcCustomLoginAutocomplete.countries };
            }
            if (Array.isArray(wcCustomLoginAutocomplete.types) && wcCustomLoginAutocomplete.types.length > 0) {
                options.types = wcCustomLoginAutocomplete.types;
            }
        }
        // Define a helper to extract the address components and populate related fields.
        function applyPlaceToFields(place, prefix) {
            if (!place || !place.address_components) {
                return;
            }
            var components = {};
            place.address_components.forEach(function (component) {
                component.types.forEach(function (type) {
                    components[type] = component.long_name;
                });
            });
            var cityInput     = document.getElementById(prefix + '_city');
            var stateInput    = document.getElementById(prefix + '_state');
            var postcodeInput = document.getElementById(prefix + '_postcode');
            var countryInput  = document.getElementById(prefix + '_country');
            if (cityInput && components.locality) {
                cityInput.value = components.locality;
            }
            if (stateInput && components.administrative_area_level_1) {
                stateInput.value = components.administrative_area_level_1;
            }
            if (postcodeInput && components.postal_code) {
                postcodeInput.value = components.postal_code;
            }
            if (countryInput && components.country) {
                countryInput.value = components.country;
            }
        }
        // Find all relevant address inputs: those with a custom class or with known IDs.
        var selectors = [
            '.wc-address-autocomplete',
            '#billing_address_1',
            '#shipping_address_1',
            '#account_billing_address_1',
            '#account_shipping_address_1'
        ];
        var inputs = [];
        selectors.forEach(function (sel) {
            var els = document.querySelectorAll(sel);
            els.forEach(function (el) {
                if (el && inputs.indexOf(el) === -1) {
                    inputs.push(el);
                }
            });
        });
        inputs.forEach(function (input) {
            var autocomplete = new google.maps.places.Autocomplete(input, options);
            autocomplete.addListener('place_changed', function () {
                var place = autocomplete.getPlace();
                // Determine if this is a billing or shipping field based on its ID.
                var id = input.id || '';
                var prefix = /shipping/i.test(id) ? 'shipping' : 'billing';
                applyPlaceToFields(place, prefix);
            });
        });
    }

    // ========================================================================
    // EMAIL OTP VERIFICATION JAVASCRIPT
    // ========================================================================

    var otpInput = document.getElementById('wccl-otp-input');
    var verifyBtn = document.getElementById('wccl-verify-otp-btn');
    var resendBtn = document.getElementById('wccl-resend-otp-btn');
    var messageDiv = document.getElementById('wccl-otp-message');
    var timerSpan = document.getElementById('wccl-otp-timer');
    var nonceInput = document.getElementById('wccl-otp-nonce');
    var ajaxUrlInput = document.getElementById('wccl-ajax-url');
    var expiresInput = document.getElementById('wccl-otp-expires');

    if (!otpInput || !verifyBtn) {
        return; // OTP UI not present on this page
    }

    var countdownInterval = null;

    // Show message function
    function showMessage(message, type) {
        if (!messageDiv) return;
        messageDiv.textContent = message;
        messageDiv.className = 'wccl-otp-message wccl-' + type;
        messageDiv.style.display = 'block';
    }

    // Hide message function
    function hideMessage() {
        if (!messageDiv) return;
        messageDiv.style.display = 'none';
    }

    // Update countdown timer
    function updateCountdown() {
        if (!expiresInput || !timerSpan) return;

        var expires = parseInt(expiresInput.value, 10);
        if (!expires) return;

        var now = Math.floor(Date.now() / 1000);
        var remaining = expires - now;

        if (remaining <= 0) {
            timerSpan.textContent = '';
            if (resendBtn) {
                resendBtn.disabled = false;
            }
            if (countdownInterval) {
                clearInterval(countdownInterval);
            }
            return;
        }

        var minutes = Math.floor(remaining / 60);
        var seconds = remaining % 60;
        timerSpan.textContent = 'Code expires in ' + minutes + ':' + (seconds < 10 ? '0' : '') + seconds;

        if (resendBtn) {
            resendBtn.disabled = true;
        }
    }

    // Start countdown
    if (expiresInput && expiresInput.value) {
        updateCountdown();
        countdownInterval = setInterval(updateCountdown, 1000);
    }

    // Verify OTP button click
    verifyBtn.addEventListener('click', function() {
        var otp = otpInput.value.trim();

        if (!otp || otp.length !== 6 || !/^\d{6}$/.test(otp)) {
            showMessage('Please enter a valid 6-digit code.', 'error');
            return;
        }

        hideMessage();
        verifyBtn.disabled = true;
        verifyBtn.textContent = 'Verifying...';

        var formData = new FormData();
        formData.append('action', 'wccl_verify_otp');
        formData.append('otp', otp);
        formData.append('nonce', nonceInput.value);

        fetch(ajaxUrlInput.value, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
        .then(function(response) { return response.json(); })
        .then(function(data) {
            verifyBtn.disabled = false;
            verifyBtn.textContent = 'Verify';

            if (data.success) {
                showMessage(data.data.message, 'success');
                otpInput.disabled = true;
                verifyBtn.disabled = true;
                if (resendBtn) {
                    resendBtn.disabled = true;
                }
                if (countdownInterval) {
                    clearInterval(countdownInterval);
                }
                // Redirect to My Account page after 2 seconds
                setTimeout(function() {
                    // Try to get WooCommerce my-account URL, fallback to reload
                    var myAccountUrl = '/my-account/';
                    window.location.href = myAccountUrl;
                }, 2000);
            } else {
                showMessage(data.data.message, 'error');
                otpInput.value = '';
                otpInput.focus();
            }
        })
        .catch(function(error) {
            verifyBtn.disabled = false;
            verifyBtn.textContent = 'Verify';
            showMessage('An error occurred. Please try again.', 'error');
        });
    });

    // Resend OTP button click
    if (resendBtn) {
        resendBtn.addEventListener('click', function() {
            if (resendBtn.disabled) {
                return;
            }

            hideMessage();
            resendBtn.disabled = true;
            var originalText = resendBtn.textContent;
            resendBtn.textContent = 'Sending...';

            var formData = new FormData();
            formData.append('action', 'wccl_resend_otp');
            formData.append('nonce', nonceInput.value);

            fetch(ajaxUrlInput.value, {
                method: 'POST',
                credentials: 'same-origin',
                body: formData
            })
            .then(function(response) { return response.json(); })
            .then(function(data) {
                resendBtn.textContent = originalText;

                if (data.success) {
                    showMessage(data.data.message, 'success');
                    otpInput.value = '';
                    otpInput.focus();

                    // Update expiry time and restart countdown
                    if (data.data.expires) {
                        expiresInput.value = data.data.expires;
                        if (countdownInterval) {
                            clearInterval(countdownInterval);
                        }
                        updateCountdown();
                        countdownInterval = setInterval(updateCountdown, 1000);
                    }
                } else {
                    showMessage(data.data.message, 'error');
                    resendBtn.disabled = false;
                }
            })
            .catch(function(error) {
                resendBtn.textContent = originalText;
                resendBtn.disabled = false;
                showMessage('An error occurred. Please try again.', 'error');
            });
        });
    }

    // Allow Enter key to submit OTP
    otpInput.addEventListener('keypress', function(e) {
        if (e.key === 'Enter' || e.keyCode === 13) {
            e.preventDefault();
            verifyBtn.click();
        }
    });

    // Only allow numeric input
    otpInput.addEventListener('input', function() {
        this.value = this.value.replace(/[^0-9]/g, '');
    });
});