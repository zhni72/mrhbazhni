jQuery(document).ready(function($) {
    console.log('City Tours Dashboard loaded');
    
    // Rafraîchissement auto des stats
    setInterval(function() {
        $('.ctb-stat-card').fadeOut(100).fadeIn(100);
    }, 30000);
});