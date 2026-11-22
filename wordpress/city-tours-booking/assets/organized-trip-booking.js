(function () {
    'use strict';

    const config = window.mrhbaOrganizedBooking || {};
    const i18n = config.i18n || {};

    function ready(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback);
            return;
        }

        callback();
    }

    function post(action, data, signal) {
        const body = new URLSearchParams();
        body.set('action', action);
        body.set('nonce', config.nonce || '');

        Object.keys(data).forEach(function (key) {
            body.set(key, data[key]);
        });

        return fetch(config.ajax_url || '', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            signal: signal,
            body: body.toString()
        }).then(function (response) {
            return response.json();
        });
    }

    function initWidget(widget) {
        const bookingCard = widget.closest('.mrhba-product-booking-card');
        if (bookingCard) {
            bookingCard.classList.add('mrhba-product-booking-card--organized');
        }

        const form = widget.querySelector('.mrhba-organized-booking__form');
        const departure = form.querySelector('[name="departure_id"]');
        const pickup = form.querySelector('[name="pickup_id"]');
        const adults = form.querySelector('[name="adults"]');
        const children = form.querySelector('[name="children"]');
        const submit = form.querySelector('.mrhba-organized-booking__submit');
        const message = form.querySelector('.mrhba-organized-booking__message');
        let quoteReady = false;
        let busy = false;
        let quoteTimer = null;
        let quoteRequestId = 0;
        let activeQuoteController = null;
        let lastSuccessfulQuoteKey = '';

        function value(name) {
            const field = form.querySelector('[name="' + name + '"]');
            return field ? field.value : '';
        }

        function requestData() {
            return {
                product_id: value('product_id'),
                departure_id: value('departure_id'),
                pickup_id: value('pickup_id'),
                adults: value('adults'),
                children: value('children'),
                session_id: value('session_id'),
                transaction_token: value('transaction_token')
            };
        }

        function quoteKey(data) {
            return [
                data.product_id,
                data.departure_id,
                data.pickup_id,
                data.adults,
                data.children
            ].join('|');
        }

        function setMessage(text, isError) {
            message.textContent = text || '';
            message.classList.toggle('is-error', !!isError);
        }

        function setSummary(key, text) {
            const node = form.querySelector('[data-summary="' + key + '"]');
            if (node) {
                node.textContent = text || '-';
            }
        }

        function setBusy(nextBusy) {
            busy = nextBusy;
            submit.disabled = busy || !quoteReady;
            submit.textContent = busy ? (i18n.loading || 'Checking availability...') : (i18n.continue || 'Continue to checkout');
        }

        function resetQuote() {
            quoteReady = false;
            submit.disabled = true;
            setSummary('total', '-');
        }

        function selectedRequiredFields() {
            return departure.value !== '' && pickup.value !== '';
        }

        function normalizeTravellers() {
            const adultCount = Math.max(1, parseInt(adults.value || '1', 10));
            const childCount = Math.max(0, parseInt(children.value || '0', 10));
            adults.value = String(adultCount);
            children.value = String(childCount);
            setSummary('travellers', String(adultCount + childCount));
        }

        function cancelPendingQuote() {
            if (quoteTimer) {
                window.clearTimeout(quoteTimer);
                quoteTimer = null;
            }

            if (activeQuoteController) {
                activeQuoteController.abort();
                activeQuoteController = null;
            }
        }

        function requestQuote() {
            normalizeTravellers();
            const data = requestData();
            const nextQuoteKey = quoteKey(data);

            if (quoteReady && nextQuoteKey === lastSuccessfulQuoteKey) {
                return;
            }

            resetQuote();

            if (!selectedRequiredFields()) {
                cancelPendingQuote();
                setMessage('');
                return;
            }

            if (activeQuoteController) {
                activeQuoteController.abort();
            }

            const requestId = quoteRequestId + 1;
            quoteRequestId = requestId;
            activeQuoteController = typeof AbortController !== 'undefined'
                ? new AbortController()
                : null;

            setBusy(true);
            setMessage(i18n.loading || 'Checking availability...', false);

            post(
                'mrhba_organized_trip_quote',
                data,
                activeQuoteController ? activeQuoteController.signal : undefined
            ).then(function (response) {
                if (requestId !== quoteRequestId) {
                    return;
                }

                if (!response || !response.success) {
                    const error = response && response.data && response.data.message ? response.data.message : (i18n.defaultError || "We couldn't complete your booking. Please try again or contact us.");
                    setMessage(error, true);
                    return;
                }

                const data = response.data || {};
                quoteReady = true;
                lastSuccessfulQuoteKey = nextQuoteKey;
                setSummary('departure', data.departure && data.departure.label ? data.departure.label : '-');
                setSummary('pickup', data.pickup && data.pickup.label ? data.pickup.label : '-');
                setSummary('pickup_time', data.pickup && data.pickup.time ? data.pickup.time : '-');
                setSummary('travellers', data.travellers && data.travellers.label ? data.travellers.label : '-');
                setSummary('total', data.price && data.price.display ? data.price.display : '-');
                setMessage(data.departure && data.departure.state ? data.departure.state : 'Available', false);
            }).catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }

                if (requestId !== quoteRequestId) {
                    return;
                }

                setMessage(i18n.defaultError || "We couldn't complete your booking. Please try again or contact us.", true);
            }).finally(function () {
                if (requestId === quoteRequestId) {
                    activeQuoteController = null;
                    setBusy(false);
                }
            });
        }

        function scheduleQuote() {
            normalizeTravellers();
            const nextQuoteKey = quoteKey(requestData());
            if (quoteReady && nextQuoteKey === lastSuccessfulQuoteKey) {
                return;
            }

            resetQuote();

            if (!selectedRequiredFields()) {
                cancelPendingQuote();
                setMessage('');
                return;
            }

            if (quoteTimer) {
                window.clearTimeout(quoteTimer);
            }

            quoteTimer = window.setTimeout(function () {
                quoteTimer = null;
                requestQuote();
            }, 300);
        }

        form.querySelectorAll('[data-step]').forEach(function (button) {
            button.addEventListener('click', function () {
                const target = button.getAttribute('data-target');
                const field = target === 'children' ? children : adults;
                const min = target === 'children' ? 0 : 1;
                const step = parseInt(button.getAttribute('data-step') || '0', 10);
                const current = parseInt(field.value || String(min), 10);
                field.value = String(Math.max(min, current + step));
                scheduleQuote();
            });
        });

        [departure, pickup, adults, children].forEach(function (field) {
            field.addEventListener('change', scheduleQuote);
            if (field.type === 'number') {
                field.addEventListener('input', scheduleQuote);
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (busy) {
                return;
            }

            if (!quoteReady) {
                cancelPendingQuote();
                requestQuote();
                return;
            }

            setBusy(true);
            setMessage(i18n.loading || 'Checking availability...', false);

            post('mrhba_organized_trip_add_to_cart', requestData()).then(function (response) {
                if (!response || !response.success) {
                    const error = response && response.data && response.data.message ? response.data.message : (i18n.defaultError || "We couldn't complete your booking. Please try again or contact us.");
                    setMessage(error, true);
                    return;
                }

                submit.disabled = true;
                window.location.href = response.data && response.data.checkout_url ? response.data.checkout_url : (config.checkout_url || '/checkout/');
            }).catch(function () {
                setMessage(i18n.defaultError || "We couldn't complete your booking. Please try again or contact us.", true);
            }).finally(function () {
                setBusy(false);
            });
        });

        normalizeTravellers();
    }

    ready(function () {
        document.querySelectorAll('.mrhba-organized-booking').forEach(initWidget);
    });
})();
