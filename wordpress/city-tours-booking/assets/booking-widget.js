/**
 * City Tours Booking Widget - Version 2.0.0
 * Dynamic product ID from API + Auto clear cart + Direct checkout
 */

const CTB_DEBUG = Boolean(window.ctb_ajax && window.ctb_ajax.debug);
const ctbDebug = (...args) => {
    if (CTB_DEBUG && window.console && console.log) {
        console.log(...args);
    }
};

class CityToursBooking {
    constructor(container) {
        ctbDebug('🔧 CityToursBooking 2.0.0 initialisé');
        
        this.container = container;
        this.tourId = container.dataset.tourId;
        this.apiBase = window.ctb_ajax?.api_base || '/wp-json/city-tours/v1/';
        this.bookingInitUrl = window.ctb_ajax?.booking_init_url || this.apiBase + 'init-booking';
        
        this.init();
    }

    init() {
        ctbDebug('🔄 Initialisation du widget...');
        
        this.currentPricing = {
            adult_price: parseFloat(this.container.dataset.adultPrice) || 50,
            child_price: parseFloat(this.container.dataset.childPrice) || 25,
            currency: 'EUR',
            currency_symbol: '€',
            season_name: 'Standard'
        };
        
        ctbDebug('💰 Prix initiaux:', this.currentPricing);
        
        this.capacityLimits = {
            min: Math.max(parseInt(this.container.dataset.minCapacity) || 1, 1),
            max: Math.max(parseInt(this.container.dataset.maxCapacity) || 12, 1)
        };

        if (this.capacityLimits.max < this.capacityLimits.min) {
            this.capacityLimits.max = 12;
        }

        this.bindEvents();
        this.loadSeasonalPricing();
        this.initAvailabilityCheck();
        this.updateBookingSummary();
        
    }

    bindEvents() {
        const form = this.container.querySelector('.ctb-booking-form');
        const dateInput = this.container.querySelector('.ctb-date-input');
        
        if (form) {
            form.addEventListener('submit', (e) => this.handleSubmit(e));
        }
        
        if (dateInput) {
            dateInput.addEventListener('change', () => {
                ctbDebug('📅 Date changée:', dateInput.value);
                this.loadSeasonalPricing(dateInput.value);
                this.updateBookingSummary();
                setTimeout(() => this.checkAvailability(), 100);
            });
        }
        
        this.setupParticipantListeners();
        this.setupSlotListeners();
    }

    setupParticipantListeners() {
        const adultsInput = this.container.querySelector('select[id*="adult"]');
        const childrenInput = this.container.querySelector('select[id*="child"]');
        
        const updateHandler = () => {
            this.enforceParticipantLimit();
            const participants = this.getParticipantsData();
            ctbDebug('👥 Participants mis à jour:', participants);
            this.updateTotalDisplay();
            
            const date = this.getDateData();
            if (date && participants.total > 0) {
                setTimeout(() => this.checkAvailability(date, participants.total), 300);
            }
        };
        
        if (adultsInput) adultsInput.addEventListener('change', updateHandler);
        if (childrenInput) childrenInput.addEventListener('change', updateHandler);
        
        setTimeout(updateHandler, 200);
    }

    setupSlotListeners() {
        const slotInput = this.getSlotInput();
        if (slotInput) {
            slotInput.addEventListener('change', () => {
                this.clearMessages();
                this.updateBookingSummary();
            });
        }
    }

    getParticipantsData() {
        const adultsInput = this.container.querySelector('select[id*="adult"]');
        const childrenInput = this.container.querySelector('select[id*="child"]');
        
        const adults = adultsInput ? parseInt(adultsInput.value) || 1 : 1;
        const children = childrenInput ? parseInt(childrenInput.value) || 0 : 0;
        
        return { adults, children, total: adults + children };
    }

    enforceParticipantLimit() {
        const adultsInput = this.container.querySelector('select[id*="adult"]');
        const childrenInput = this.container.querySelector('select[id*="child"]');

        if (!adultsInput || !childrenInput) {
            return;
        }

        let adults = Math.max(parseInt(adultsInput.value) || 1, 1);
        let children = Math.max(parseInt(childrenInput.value) || 0, 0);

        adultsInput.value = String(adults);
        childrenInput.value = String(children);
    }

    getDateData() {
        const dateInput = this.container.querySelector('.ctb-date-input');
        return dateInput ? dateInput.value : null;
    }

    getSlotInput() {
        return this.container.querySelector('.ctb-slot-select');
    }

    getSlotData() {
        const slotInput = this.getSlotInput();
        return slotInput ? parseInt(slotInput.value) || 0 : 0;
    }

    formatDisplayPrice(amount) {
        const value = parseFloat(amount);
        return Number.isFinite(value) ? `${value.toFixed(2)} EUR` : '-';
    }

    formatDisplayDate(dateValue) {
        if (!dateValue) {
            return '-';
        }

        const parts = String(dateValue).split('-').map((part) => parseInt(part, 10));
        if (parts.length !== 3 || parts.some((part) => !Number.isFinite(part))) {
            return dateValue;
        }

        const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
        return new Intl.DateTimeFormat('en-GB', {
            day: 'numeric',
            month: 'long',
            year: 'numeric'
        }).format(date);
    }

    formatTravellers(adults, children) {
        const adultLabel = `${adults} ${adults === 1 ? 'adult' : 'adults'}`;
        const childLabel = children > 0 ? `${children} ${children === 1 ? 'child' : 'children'}` : '';
        return childLabel ? `${adultLabel} · ${childLabel}` : adultLabel;
    }

    getSelectedSlotLabel() {
        const slotInput = this.getSlotInput();
        if (!slotInput || !slotInput.value) {
            return '-';
        }

        const selectedOption = slotInput.options[slotInput.selectedIndex];
        return selectedOption ? selectedOption.textContent.trim() : '-';
    }

    updateBookingSummary(totalValue = null) {
        const participants = this.getParticipantsData();
        const total = totalValue === null
            ? this.calculateTotal(participants.adults, participants.children)
            : totalValue;

        const summaryValues = {
            date: this.formatDisplayDate(this.getDateData()),
            slot: this.getSelectedSlotLabel(),
            travellers: this.formatTravellers(participants.adults, participants.children),
            total: this.formatDisplayPrice(total)
        };

        Object.entries(summaryValues).forEach(([key, value]) => {
            const element = this.container.querySelector(`[data-city-summary="${key}"]`);
            if (element) {
                element.textContent = value;
            }
        });
    }

    async handleSubmit(e) {
        e.preventDefault();
        ctbDebug('🚀 Début du processus de réservation');
        
        const date = this.getDateData();
        const participants = this.getParticipantsData();
        const slotId = this.getSlotData();
        
        if (!this.validateBookingData(date, participants.adults, participants.children, slotId)) {
            return;
        }
        
        const totalPrice = this.calculateTotal(participants.adults, participants.children);
        
        ctbDebug('💰 Total calculé:', totalPrice);
        
        await this.processBooking(date, participants.adults, participants.children, slotId, totalPrice);
    }

    validateBookingData(date, adults, children, slotId) {
        if (!date) {
            this.showMessage('Please select a date', 'error');
            return false;
        }
        
        if (adults < 1) {
            this.showMessage('Please select at least one adult guest.', 'error');
            return false;
        }

        const totalParticipants = adults + children;
        const minCapacity = this.capacityLimits.min;
        const maxCapacity = this.capacityLimits.max;

        if (children < 0) {
            this.showMessage('Invalid child participant count.', 'error');
            return false;
        }

        if (totalParticipants < minCapacity) {
            this.showMessage(`This tour requires a minimum of ${minCapacity} participants.`, 'error');
            return false;
        }

        if (totalParticipants > maxCapacity) {
            this.showMessage(`This tour accepts a maximum of ${maxCapacity} participants.`, 'error');
            return false;
        }

        if (!slotId) {
            this.showMessage('Please choose a time slot.', 'error');
            return false;
        }
        
        return true;
    }

    async processBooking(date, adults, children, slotId, totalPrice) {
        let userErrorMessage = 'Erreur création réservation';
        try {
            this.setLoadingState(true);
            
            ctbDebug('📡 Étape 1 : Création réservation temporaire...');
            
            const response = await fetch(this.bookingInitUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    tour_id: parseInt(this.tourId),
                    date: date,
                    slot_id: slotId,
                    adults: adults,
                    children: children,
                    total_price: totalPrice,
                    currency: 'EUR'
                })
            });
            
            const contentType = (response.headers.get('content-type') || '').split(';')[0].trim().toLowerCase();
            if (contentType !== 'application/json' && !/^application\/[a-z0-9!#$&^_.+-]+\+json$/.test(contentType)) {
                throw new Error('Invalid booking response');
            }

            let result;
            try {
                result = await response.json();
            } catch (parseError) {
                throw new Error('Invalid booking response');
            }
            ctbDebug('✅ Réponse API:', result);
            
            if (!response.ok || !result || result.success !== true || !result.data || !result.data.reservation_id) {
                // Only known public callback messages may reach the customer.
                const message = result && result.success === false && typeof result.error === 'string' ? result.error : '';
                const publicMessages = [
                    'Missing required booking data',
                    'Bookings require at least one adult.',
                    'Invalid child participant count.',
                    'Invalid date format',
                    'No WooCommerce product is mapped to this tour',
                    'Please choose an available time slot for this tour date',
                    'Invalid calculated price',
                    'Reservation could not be created',
                    'Server error while creating reservation'
                ];
                const capacityMessage = /^(?:This tour requires a minimum of \d+ participants\.|This tour accepts a maximum of \d+ participants\.|Only \d+ place\(s\) available)$/.test(message);
                if (message.length <= 160 && (publicMessages.includes(message) || capacityMessage)) {
                    userErrorMessage = message;
                }
                throw new Error('Booking initialization failed');
            }
            
            ctbDebug('🎉 Réservation temporaire créée ID:', result.data.reservation_id);
            
            // Récupération dynamique du product_id (depuis l'API uniquement)
            let productId = null;
            
            if (result.data.wc_product_id && result.data.wc_product_id > 0) {
                productId = result.data.wc_product_id;
                ctbDebug('✅ Product ID depuis API:', productId);
            } else {
                userErrorMessage = 'Aucun produit WooCommerce associé à ce tour. Veuillez contacter l\'administrateur.';
                throw new Error('Missing booking product');
            }
            
            ctbDebug('🛒 Préparation de l\'ajout au panier avec product_id:', productId, 'prix:', totalPrice);
            
            // Vider le panier avant d'ajouter (évite les doublons)
            ctbDebug('🗑️ Vidage du panier...');
            await this.clearCart();
            
            const serverTotal = parseFloat(result.data.total_price || result.data.final_total || totalPrice);

            // Ajouter au panier
            const formData = new URLSearchParams();
            formData.append('product_id', productId);
            formData.append('quantity', '1');
            formData.append('custom_price', serverTotal);
            formData.append('reservation_id', result.data.reservation_id);
            formData.append('token', result.data.reservation_token);
            
            const addToCartResponse = await fetch('/?wc-ajax=add_to_cart', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData,
                credentials: 'include'
            });
            
            if (!addToCartResponse.ok) {
                throw new Error('Erreur HTTP ' + addToCartResponse.status);
            }
            
            const responseText = await addToCartResponse.text();
            ctbDebug('📦 Réponse add_to_cart:', responseText);
            
            // Vérifier que l'ajout a réussi
            try {
                const addResult = JSON.parse(responseText);
                if (addResult.error) {
                    throw new Error('Erreur WooCommerce: ' + JSON.stringify(addResult));
                }
            } catch (e) {
                if (responseText.includes('error')) {
                    throw new Error('Erreur WooCommerce: réponse inattendue');
                }
            }
            
            window.location.href = '/checkout/';
            
        } catch (error) {
            console.error('❌ Erreur dans processBooking');
            this.showMessage('❌ ' + userErrorMessage, 'error');
            this.setLoadingState(false);
        }
    }

    async clearCart() {
        try {
            // Méthode 1: via WC AJAX (si disponible)
            const response = await fetch('/?wc-ajax=clear_cart', {
                method: 'POST',
                credentials: 'include'
            });
            
            if (response.ok) {
                return true;
            }
        } catch (e) {
            ctbDebug('⚠️ clear_cart non disponible, tentative alternative');
        }
        
        // Méthode 2: via redirect avec paramètre
        try {
            await fetch(window.location.href + '?clear_cart=1', {
                method: 'GET',
                credentials: 'include'
            });
        } catch (e) {
            ctbDebug('⚠️ Impossible de vider le panier:', e);
        }
        
        return false;
    }

    calculateTotal(adults, children) {
        const subtotal = (adults * this.currentPricing.adult_price) + (children * this.currentPricing.child_price);
        const discountRate = this.getGroupDiscountRate(adults + children);
        return subtotal - (subtotal * discountRate);
    }

    getGroupDiscountRate(totalParticipants) {
        if (totalParticipants >= 9 && totalParticipants <= 12) {
            return 0.15;
        }

        if (totalParticipants >= 5 && totalParticipants <= 8) {
            return 0.10;
        }

        return 0;
    }

    updateTotalDisplay() {
        const participants = this.getParticipantsData();
        const total = this.calculateTotal(participants.adults, participants.children);
        
        const totalElement = this.container.querySelector('.ctb-total-amount');
        if (totalElement) {
            totalElement.textContent = this.formatDisplayPrice(total);
        }
        
        this.updatePriceBreakdown(participants.adults, participants.children, total);
        this.updateBookingSummary(total);
    }

    updatePriceLabels(adultPrice, childPrice) {
        const adultPriceValue = parseFloat(adultPrice);
        const childPriceValue = parseFloat(childPrice);
        const adultLabel = this.container.querySelector('.ctb-price-display[data-type="adult"]');
        const childLabel = this.container.querySelector('.ctb-price-display[data-type="child"]');

        if (adultLabel && Number.isFinite(adultPriceValue)) {
            adultLabel.textContent = `${adultPriceValue.toFixed(2)}${this.currentPricing.currency_symbol}`;
            adultLabel.dataset.basePrice = String(adultPriceValue);
        }

        if (childLabel && Number.isFinite(childPriceValue)) {
            childLabel.textContent = `${childPriceValue.toFixed(2)}${this.currentPricing.currency_symbol}`;
            childLabel.dataset.basePrice = String(childPriceValue);
        }
    }

    updatePriceBreakdown(adults, children, total) {
        let breakdownElement = this.container.querySelector('.ctb-price-breakdown');
        
        if (!breakdownElement) {
            breakdownElement = document.createElement('div');
            breakdownElement.className = 'ctb-price-breakdown';
            const totalSection = this.container.querySelector('.ctb-total-section');
            if (totalSection) {
                totalSection.appendChild(breakdownElement);
            }
        }
        
        if (adults > 0 || children > 0) {
            const subtotal = (adults * this.currentPricing.adult_price) + (children * this.currentPricing.child_price);
            const discountRate = this.getGroupDiscountRate(adults + children);
            const discountAmount = subtotal * discountRate;
            breakdownElement.innerHTML = `
                ${adults > 0 ? `<div class="ctb-breakdown-line">
                    <span>Adults (${adults})</span>
                    <span>${adults} × ${this.currentPricing.adult_price} = ${(adults * this.currentPricing.adult_price).toFixed(2)} EUR</span>
                </div>` : ''}
                ${children > 0 ? `<div class="ctb-breakdown-line">
                    <span>Children (${children})</span>
                    <span>${children} × ${this.currentPricing.child_price} = ${(children * this.currentPricing.child_price).toFixed(2)} EUR</span>
                </div>` : ''}
                ${discountRate > 0 ? `<div class="ctb-breakdown-line">
                    <span>Group discount (${Math.round(discountRate * 100)}%)</span>
                    <span>-${discountAmount.toFixed(2)} EUR</span>
                </div>` : ''}
                <div class="ctb-breakdown-total">
                    <strong>Total: ${total.toFixed(2)} EUR</strong>
                </div>
            `;
            breakdownElement.style.display = 'block';
        } else {
            breakdownElement.style.display = 'none';
        }
    }

    async loadSeasonalPricing(date = null) {
        try {
            if (!date) date = this.getDateData();
            if (!date) return;
            
            const response = await fetch(window.ctb_ajax?.ajax_url || '/wp-admin/admin-ajax.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'ctb_get_seasonal_pricing',
                    tour_id: this.tourId,
                    date: date
                })
            });
            
            const result = await response.json();
            
            if (result.success) {
                const adultPrice = parseFloat(result.data.adult_price);
                const childPrice = parseFloat(result.data.child_price);

                if (!Number.isFinite(adultPrice) || !Number.isFinite(childPrice)) {
                    return;
                }

                this.currentPricing.adult_price = adultPrice;
                this.currentPricing.child_price = childPrice;
                this.currentPricing.season_name = result.data.season_name;
                this.updateSeasonDisplay(result.data.season_name);
                this.updatePriceLabels(adultPrice, childPrice);
                this.updateTotalDisplay();
                ctbDebug('✅ Prix saisonniers:', this.currentPricing);
            }
        } catch (error) {
            console.error('❌ Erreur chargement prix:', error);
        }
    }

    translateSeasonName(seasonName) {
        return String(seasonName)
            .replace('Haute Saison Été', 'Summer High Season')
            .replace('Moyenne Saison Automne', 'Autumn Mid Season')
            .replace('Basse Saison Fin', 'Year-End Low Season')
            .replace('Basse Saison Hiver', 'Winter Low Season')
            .replace('Moyenne Saison Printemps', 'Spring Mid Season')
            .replace('Standard (prix par défaut)', 'Standard');
    }

    updateSeasonDisplay(seasonName) {
        let seasonIndicator = this.container.querySelector('.ctb-season-indicator');
        if (!seasonIndicator) {
            seasonIndicator = document.createElement('div');
            seasonIndicator.className = 'ctb-season-indicator';
            const form = this.container.querySelector('.ctb-booking-form');
            if (form) form.insertBefore(seasonIndicator, form.firstChild);
        }
        seasonIndicator.innerHTML = `<span class="ctb-season-label">Season</span>: <strong>${this.translateSeasonName(seasonName)}</strong>`;
    }

    async checkAvailability(date = null, participants = null) {
        if (!date) date = this.getDateData();
        if (!participants) participants = this.getParticipantsData().total;
        
        if (!date || participants < 1) {
            this.updateAvailabilityDisplay(false, "Select a date and guests");
            return { available: true, message: "Check availability" };
        }
        
        this.updateAvailabilityDisplay(true, "Available · Fast confirmation");
        return { available: true, message: "Available" };
    }

    initAvailabilityCheck() {
        if (!this.container.querySelector('.ctb-availability')) {
            const form = this.container.querySelector('.ctb-booking-form');
            if (form) {
                const availabilityElement = document.createElement('div');
                availabilityElement.className = 'ctb-availability';
                availabilityElement.innerHTML = `<div class="ctb-availability-status"><span class="ctb-availability-icon">⏳</span><span class="ctb-availability-text">Select a date</span></div>`;
                form.appendChild(availabilityElement);
            }
        }
    }

    updateAvailabilityDisplay(isAvailable, message) {
        const availabilityElement = this.container.querySelector('.ctb-availability');
        if (!availabilityElement) return;
        const icon = isAvailable ? '✅' : '❌';
        availabilityElement.innerHTML = `<div class="ctb-availability-status"><span class="ctb-availability-icon">${icon}</span><span class="ctb-availability-text">${message}</span></div>`;
    }

    setLoadingState(loading) {
        const button = this.container.querySelector('.ctb-book-button');
        if (button) {
            button.disabled = loading;
            button.innerHTML = loading ? 'Processing...' : 'Reserve now';
        }
    }

    showMessage(message, type = 'info') {
        this.clearMessages();
        const messageElement = document.createElement('div');
        messageElement.className = `ctb-message ctb-message-${type}`;
        messageElement.textContent = message;
        const form = this.container.querySelector('.ctb-booking-form');
        if (form) form.parentNode.insertBefore(messageElement, form);
        setTimeout(() => messageElement.remove(), 5000);
    }

    clearMessages() {
        document.querySelectorAll('.ctb-message').forEach(msg => msg.remove());
    }
}

function initializeAllWidgets() {
    document.querySelectorAll('.ctb-booking-widget').forEach((widget, index) => {
        try {
            new CityToursBooking(widget);
        } catch (error) {
            console.error(`❌ Erreur widget ${index + 1}:`, error);
        }
    });
}

document.addEventListener('DOMContentLoaded', initializeAllWidgets);
if (document.readyState === 'complete') setTimeout(initializeAllWidgets, 100);
