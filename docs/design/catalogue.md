# Catalogue quarantine

NameSilo may return a successful price list in which one ending's row is unusable. `Registrars/NameSilo/Api/ResponseParser`
reads each row on its own and turns an unusable row into an explicit null; it never becomes a zero or a confirmed
no-price quote. `Registrars/NameSilo/OfferFeed` needs all three prices (registration, renewal, transfer): one unusable
field quarantines the whole ending, and the feed records every annual cost of that ending as unknown. Other endings
keep refreshing. Two replies are still refused whole, so no ending refreshes: one with an ending key that is not a
valid name, and one in which no row is usable (`ResponseParser::prices`).

The feed's result goes through the offer writer (`Catalogue/Publication/OfferMutation` and `Catalogue/Pricing/PriceWriter`)
under the offer writer's locks and revision check ([lock order](data-model.md#lock-order)). An unknown cost is stored as
unknown, never as zero, and only a newer observation replaces a saved cost. The facts check for an ending also
refuses a quarantined row, so a quarantined ending is not offered for new orders.

Staff see a quarantined ending on **What you sell** as **Cost missing** (`Catalogue/Staff/Snapshots`). A holding
whose renewal cost is unknown keeps its renewal retail. For a holding that the reminder run selects (`Reminders`) and
that passes the eligibility checks at the top of `RenewalReminders::plan`, an unknown renewal cost raises the
`unknown_cost` alert, shown on the staff domain page under **Renewal price**; a missing expiry raises
`unknown_expiry`, shown under **Expires**, before the cost is checked. Existing invoices and frozen obligations are
unchanged. A fresh valid price row restores the ending.

This row handling does not relax money syntax, account binding, term acceptance, seller selection, margin policy,
renewal safety or purchase evidence. A malformed sold ending still refuses quotation and sale.
