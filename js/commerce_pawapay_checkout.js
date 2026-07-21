(function ($, Drupal, once) {
  'use strict';

  Drupal.behaviors.commercePawaPayCheckout = {
    attach: function (context) {
      // Look for the checkout form.
      const $form = $(once('commerce-pawapay-submit', 'form.commerce-checkout-form', context));
      
      if ($form.length) {
        $form.on('submit', function (e) {
          // Check if a PawaPay payment method is selected.
          // In Drupal Commerce, the selected payment method radio usually has a specific data attribute or name.
          const $selectedGateway = $('input[name="payment_information[payment_method]"]:checked', $form);
          
          // We look for "pawapay" in the ID or value.
          const isPawaPay = $selectedGateway.val() && $selectedGateway.val().indexOf('pawapay') !== -1;
          
          // Also check for the "add-payment-method" case where pawapay is the plugin ID.
          const isAddingPawaPay = $('input[value="pawapay"]', $form).length > 0;

          if (isPawaPay || isAddingPawaPay) {
            const $submitButton = $form.find('#edit-actions-next, #edit-submit, .button--primary').last();
            
            if ($submitButton.length && !$submitButton.prop('disabled')) {
              // Delay slightly to ensure Drupal's own validation can run if needed.
              setTimeout(function() {
                $submitButton.prop('disabled', true);
                $submitButton.addClass('is-processing');
                
                // Store original text to restore if needed (though on checkout it usually redirects).
                $submitButton.data('original-text', $submitButton.val() || $submitButton.text());
                
                const processingText = Drupal.t('Processing... Check your phone');
                if ($submitButton.is('input')) {
                  $submitButton.val(processingText);
                } else {
                  $submitButton.text(processingText);
                }
              }, 10);
            }
          }
        });
      }
    }
  };

})(jQuery, Drupal, once);
