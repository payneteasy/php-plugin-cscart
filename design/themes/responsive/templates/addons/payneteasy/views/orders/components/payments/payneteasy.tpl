{if $payment_method.processor_params.payment_method == 'direct'}
    {* The card is not asked for here: the shop saves the checkout fields with the order.
       It is entered on the card page of the plugin after the order is placed. *}
    {assign var="pne_card_note" value=__("payneteasy_card_after_order")}
    <div class="litecheckout__item">
        <p>{if $pne_card_note == "_payneteasy_card_after_order" || $pne_card_note == "payneteasy_card_after_order"}The card details are entered after the order is placed.{else}{$pne_card_note}{/if}</p>
    </div>
{/if}
