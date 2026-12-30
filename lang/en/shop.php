<?php

// The API's own messages that reach customers (the shop). Khmer copy: lang/km/shop.php.
// :name, :count and so on are filled in by __('shop.key', ['name' => ...]).

return [
    // Sign in, register and the account
    'auth' => [
        'registered' => 'Registration successful',
        'invalid' => 'Invalid email or password',
        'disabled' => 'This account has been disabled',
        'logged_in' => 'Login successful',
        'profile_updated' => 'Profile updated successfully',
        'logged_out' => 'Logged out successfully',
        'account_disabled' => 'This account has been disabled.',
        'no_permission' => 'You do not have permission to do this.',
        'current_password_required' => 'Enter your current password to change your email address.',
    ],

    'address' => [
        'limit' => 'You can save at most :max addresses.',
        'saved' => 'Address saved',
        'updated' => 'Address updated',
        'default_updated' => 'Default address updated',
        'deleted' => 'Address deleted',
    ],

    'cart' => [
        'added' => 'Product added to cart',
        'quantity_updated' => 'Cart quantity updated',
        'merged' => 'Cart merged',
        'removed' => 'Product removed from cart',
        'emptied' => 'Cart emptied',
        'no_options' => 'This product has no options to choose.',
        'choose_options' => 'Please choose your options.',
        'option_missing' => 'This option does not exist for this product.',
        'unavailable' => 'This product is not available.',
        'option_unavailable' => 'This option is not available.',
        'out_of_stock' => 'This product is out of stock.',
        'only_in_stock' => 'Only :stock in stock.',
        'only_in_stock_have' => 'Only :stock in stock. You already have :current in your cart.',
        'max_per_item' => 'You can order at most :max of one product.',
    ],

    'checkout' => [
        'placed' => 'Order placed successfully',
        'already_placed' => 'This order was already placed',
        'method_unavailable' => 'This payment method is not available right now.',
        'provider_error' => 'The payment service did not answer. Please try again, or choose another payment method.',
        'cart_empty' => 'Your cart is empty.',
        'no_longer_available' => ':name is no longer available.',
        'choose_options_again' => ':name: please choose your options again.',
        'out_of_stock' => ':name is out of stock.',
        'only_in_stock' => 'Only :stock of :name in stock.',
        'max_per_item' => 'You can order at most :max of :name.',
        'no_delivery' => 'We do not deliver to this province yet.',
        'a_product' => 'A product',
        'total_changed' => 'The total of your order has changed. Please check the new total before you order.',
        'refresh_page' => 'Please refresh the page to see the current total, then order again.',
    ],

    'coupon' => [
        'invalid' => 'This coupon code is not valid.',
        'not_started' => 'This coupon is not active yet.',
        'expired' => 'This coupon has expired.',
        'ends_before_start' => 'The end date must be after the start date.',
        'min_spend' => 'Spend at least $:amount to use this coupon.',
        'used_up' => 'This coupon has been fully used.',
        'already_used' => 'You have already used this coupon.',
        'no_discount' => 'This coupon gives no discount on your cart.',
        'too_many' => 'Too many wrong coupon codes. Please wait 15 minutes and try again.',
    ],

    'points' => [
        'paused' => 'Loyalty points cannot be used right now.',
        'minimum' => 'Use at least :minimum points.',
        'balance' => 'You only have :balance points.',
        'maximum' => 'You can use at most :maximum points on this order (:percent% of the goods).',
    ],

    'order' => [
        'cancelled' => 'Order cancelled',
        'cannot_cancel' => 'This order can no longer be cancelled online. Please contact us.',
        'has_payment' => 'This order has a payment and must be cancelled by our staff. Please contact us.',
        'payment_under_review' => 'We received a payment for this order and are checking it, so it cannot be cancelled now. Please contact us.',
    ],

    'return' => [
        'sent' => 'Return request sent',
        'already_asked' => 'You already asked to return this order.',
        'not_delivered' => 'You can ask for a return only after the order has been delivered.',
        'too_late' => 'You can ask for a return only within :days days after the delivery. Please contact us.',
        'note_required' => 'Please tell us what is wrong.',
        'nothing_to_answer' => 'This return request was already answered. Reload the page.',
        'answered' => 'Answer sent to the customer.',
    ],

    'payment' => [
        'confirmed' => 'Payment confirmed',
        'already_processed' => 'Payment was already processed',
        'sandbox_completed' => 'Sandbox payment completed',
        'not_found' => 'Payment not found.',
        'other_transaction' => 'This payment was already completed with a different transaction.',
        'not_pending' => 'A :status payment can no longer be completed.',
        'order_cancelled' => 'This order was cancelled, so the payment cannot be applied to it.',
        'amount_mismatch' => 'The amount does not match the payment.',
        'reference_used' => 'This transaction number was already used.',
        'flagged' => 'This payment was flagged for checking: a staff member must decide.',
    ],

    'flag' => [
        'not_open' => 'This payment has no open flag. Reload the page.',
        'cannot_confirm' => 'This payment cannot be confirmed by hand: its order no longer waits for a payment, or the money came after the order was cancelled.',
        'reviewed' => 'Marked as reviewed.',
        'confirmed' => 'Payment confirmed by hand. The order is now paid.',
    ],

    'refund' => [
        'already' => 'This payment was already refunded.',
        'not_paid' => 'Only a paid payment can be refunded.',
        'not_possible' => 'A :status order cannot be refunded here.',
        'none' => 'This payment has no refund to complete.',
        'already_completed' => 'This refund was already marked as sent.',
        'done' => 'Refund done.',
        'approved' => 'Refund approved. Send it in the PayWay portal, then mark it as sent.',
        'completed' => 'Refund marked as sent.',
    ],

    'review' => [
        'not_delivered' => 'You can review a product only after an order with it has been delivered.',
        'already_reviewed' => 'You have already reviewed this product. You can edit your review instead.',
        'thanks' => 'Thank you! Your review will appear after it has been approved.',
        'updated' => 'Your review was updated and will appear again after it has been approved.',
        'deleted' => 'Your review was deleted.',
        'anonymous' => 'Customer',
    ],

    'report' => [
        'range_too_long' => 'A report can cover at most :days days. Please choose a shorter range.',
    ],

    'flash_sale' => [
        'discount_too_big' => 'A fixed discount must be less than :price, the cheapest price a customer can buy this product for. Otherwise it would be free.',
        'percent_too_big' => 'A percent discount must be less than 100. Otherwise the product would be free.',
        'makes_free' => 'This discount would make :name free (its cheapest price is :price). Use a smaller discount.',
        'price_too_low' => 'With the flash sale ":sale" (:discount off), this price would make the product free. Use a higher price, or change the flash sale first.',
    ],

    // Dates typed by staff (coupons, flash sales, banners)
    'date' => [
        'out_of_range' => 'Choose a date from 1970 to 2037.',
    ],

    'stock' => [
        'read_only' => 'The stock cannot be changed here. Use "Adjust stock", so the change and its reason are kept in the stock history.',
        'below_zero' => 'The stock cannot go below 0 (there are :quantity now).',
        'changed' => 'The stock changed in the meantime: there are :quantity now. Check it and try again.',
        'choose_option' => 'This product has options: choose the option whose stock you want to change.',
        'unknown_option' => 'This option does not belong to the product.',
        'no_options' => 'This product has no options.',
        'adjusted' => 'Stock updated.',
    ],

    'wishlist' => [
        'full' => 'Your wishlist is full. Remove a product before adding another.',
        'added' => 'Added to your wishlist.',
        'removed' => 'Removed from your wishlist.',
    ],

    // Compare products
    'compare' => [
        'full' => 'You can compare up to :max products. Remove one first.',
    ],

    // Product specifications (admin)
    'specs' => [
        'too_many' => 'A product can have at most :max specifications.',
        'duplicate' => 'Each specification name can be used once.',
    ],

    // Home page banners (admin)
    'banner' => [
        'link_invalid' => 'The link must be a page of this shop that starts with one "/", for example /product-page.',
        'button_needs_link' => 'A banner with a button needs a link.',
        'ends_before_start' => 'The end must be after the start.',
        'image_too_small' => 'The picture must be at least :width pixels wide.',
        'image_separately' => 'Change the picture with the "Change picture" button.',
        'too_many_active' => 'There are already :max active banners. Switch one off (or wait until one ends) before switching this one on.',
    ],

    // The customer chat with the store
    'chat' => [
        'customers_only' => 'The chat is for customer accounts. Staff answer chats in the admin area.',
        'sent' => 'Message sent.',
    ],
    // Forgot, reset and change password
    'password' => [
        // The same answer whether or not the email has an account
        'link_sent' => 'If an account exists for this email, we have sent a link to reset the password. Check your inbox and spam folder.',
        'reset_done' => 'Your password has been changed. Please sign in with your new password.',
        'invalid_token' => 'This reset link is not valid or has expired. Please ask for a new one.',
        'changed' => 'Your password has been changed. Other devices have been signed out.',
        'current_wrong' => 'The current password is not correct.',
        'same_as_current' => 'The new password must be different from the current one.',
        'mail' => [
            'subject' => 'Reset your Scott Shop password',
            'greeting' => 'Hello :name,',
            'intro' => 'We received a request to reset the password of your Scott Shop account.',
            'action' => 'Choose a new password',
            'expire' => 'This link works once and expires in :minutes minutes.',
            'ignore' => 'If you did not ask for this, you can ignore this email: your password stays the same.',
            'salutation' => 'Scott Shop',
        ],
    ],

    // The email after an order is placed
    'order_mail' => [
        'subject' => 'We received your order :number',
        'greeting' => 'Thank you for your order!',
        'intro' => 'We received your order :number. Here is what you bought:',
        'total' => 'Total, with discounts and delivery: :total',
        'pay_cash' => 'You pay in cash when your order arrives.',
        'pay_online' => 'If you have not paid yet, open your order to finish the payment.',
        'action' => 'View my order',
        'salutation' => 'Scott Shop',
    ],
];
