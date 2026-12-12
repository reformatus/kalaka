/**
 * The Hungarian text of the grid page's app (S37). PHP's own text is in `Admin/Grid/Texts.php`.
 * `%d`, `%s` and `%1$s` are filled by `fmt()`.
 */

/** The grid page: tabs, toolbar, copy, paging, sorting. */
export const GRID = {
	copy: 'Táblázat másolása',
	copied: '%d sor a vágólapra másolva.',
	copyFail: 'A másolás nem sikerült.',
	perPage: 'Oldalanként',
	toolbar: 'Műveletek',
	// The one reset (search, filters, sort and counting): DataViews' own, already approved „Visszaállítás”
	// (`Translations::OVERRIDES`), so no new string.
	reset: 'Visszaállítás',
	// Filters and search.
	followsFilter: 'Az összesítő sor és a másolás a szűrt sorokra vonatkozik.',
	noMatch: 'Nincs megfelelő jelentkező.',
	// A view or a filter set with no registrations at all.
	emptyView: 'Nincs jelentkező.',
	// One more value in a list column's own filter; the owner's own word (2026-11-21).
	unanswered: 'Nincs válasz',
	// A failed table load, in the table's place.
	loadFail: 'A táblázat betöltése nem sikerült.',
	// The action bar's prefix before the buttons: what they act on. It never changes the buttons' own labels.
	// The two narrowed states: a filter alone, and a search (with or without a filter).
	prefixTotal: '%d összesen:',
	prefixFiltered: '%d szűrt:',
	prefixFound: '%d találat:',
	prefixSelected: '%d kiválasztva:',
	found: '%d jelentkező',
	none: 'Nincs jelentkező',
};

/** The sum row. */
export const SUM = {
	rows: '%d sor',
	members: '%1$s (%2$s): %3$d jelentkező',
	count: '%1$s: %2$d',
	filled: 'Kitöltve: %d',
	total: 'Összesen: %s',
	// The ticked count under the select-all checkbox, for screen readers (the cell shows the number only).
	selected: '%d kiválasztva',
	// The number in a sum cell opens the counting menu; its counting group and its screen-reader name.
	counting: 'Számolás',
	open: 'Összesítés: %s',
	// The sum row's own load failure, above a table whose rows are on screen.
	loadFail: 'Az összesítő sor betöltése nem sikerült.',
};

/** The average of a scale field: a new text. */
export const SUM_AVERAGE = 'Átlag: %s';

/**
 * The detail panel (S38). Every string is the prototype's text after the Opus lektor, approved by the owner; the tab
 * names are Adatok, Kérelmek, Pénzügyek, of which this branch has Pénzügyek.
 */
export const PANEL = {
	panel: 'Jelentkező részletei',
	close: 'Bezárás',
	tabsLabel: 'Részletek',
	// The two new tabs: „Adatok” was the field list's heading (T230), „Kérelmek” the requests block's (T3). [UNAPPROVED T951] [UNAPPROVED T952]
	tabFields: 'Adatok',
	tabRequests: 'Kérelmek',
	// The „Kérelmek” tab's count badge, for screen readers: „Kérelmek, 2 vár válaszra”. The badge itself shows only
	// the number. [UNAPPROVED T1309]
	tabRequestsAwaiting: '%d vár válaszra',
	tabMoney: 'Pénzügyek',
	// The confirmation row's two words: the confirmation decision's own state labels, as `ConfirmationRule` declares
	// them and the grid's cells already show.
	confirmed: 'Visszaigazolva',
	unconfirmed: 'Nincs visszaigazolva',
	// The money state row (money.md, "Materializer"; D10-D13): the line while the event's money is blocked or the
	// registration's last evaluation failed on a money rule, and the line under it. The second pair says nothing
	// was recorded yet (D12); the first says the earlier amounts stand (D13).
	moneyFailed: 'A fizetendő tételek újraszámolása nem sikerült.',
	moneyFailedRecorded: 'A korábbi összegek érvényesek. Visszaigazolni csak sikeres újraszámolás után lehet.',
	moneyNotComputed: 'A fizetendő tételek kiszámítása nem sikerült.',
	moneyNotComputedConfirm: 'Visszaigazolni csak sikeres számítás után lehet.',
	loading: 'Betöltés…',
	loadFail: 'A részletek betöltése nem sikerült.',
	notFound: 'A jelentkező nem található.',
	// A known code outside the holder's views (403).
	noAccess: 'Ehhez a jelentkezőhöz nincs hozzáférésed.',
	// For screen readers: the row button's name, „<kód> – részletek”.
	openRow: '%s – részletek',
};

/**
 * The „Pénzügyek” tab and its two dialogs. Most words are the owner's (topic 10, 2026-11-21) and are built
 * verbatim, approved by the owner: the payer table, the entries and the dialog fields; the
 * actions. The title field's label and hint and the „completed immediately” checkboxes with their help are #209's
 * lektor-approved texts, built verbatim by #217: [UNAPPROVED #209 T28] (#217's T32 follows it). Approved by the
 * owner: the title's empty-field message, the snackbars of a saved pair, the pair's save button, the empty list,
 * „Mentés” and „Mégse”, the preview's empty „–”; the messages (without the correction's reason message, which is gone), the
 * screen-reader text; „0 Ft”.
 */
export const MONEY = {
	payer: 'Fizető',
	owed: 'Fizetendő',
	// The two sides (topic 10): „Fizetendő” and „Befizetett”, then „Tartozás” = Fizetendő − Befizetett.
	paid: 'Befizetett',
	balance: 'Tartozás',
	// A negative „Tartozás” in the panel: „−5 000 Ft (túlfizetés)”.
	overpaid: 'túlfizetés',
	total: 'Összesen',
	entries: 'Tételek',
	date: 'Dátum',
	type: 'Típus',
	method: 'Mód',
	note: 'Megjegyzés',
	// The empty list.
	none: 'Még nincs tétel.',
	correction: 'korrekció',
	// The owner's G12 words (topic 6a): one „Tétel rögzítése” dialog (topic 10: a payment, a refund, a charge or a
	// discount), and the correction on its own: the two buttons and the
	// correction's button.
	recordEntry: 'Tétel rögzítése',
	recordCorrect: 'Korrekció rögzítése',
	amountField: 'Összeg (Ft)',
	dateField: 'Dátum',
	methodField: 'Fizetési mód',
	noteField: 'Közlemény',
	reasonField: 'Megjegyzés', // the owner's 6.8 ruling: always „Megjegyzés”
	// The dialogs' preview (topic 10): „Tartozás” replaces „egyenleg”.
	balanceNow: 'Jelenlegi tartozás',
	balanceAfter: 'Tartozás mentés után',
	// The screen-reader text of the preview's empty „–”.
	noAmount: 'még nincs összeg',
	// The dialogs' buttons.
	save: 'Mentés',
	cancel: 'Mégse',
	// The payment snackbar's text.
	saved: 'Befizetés rögzítve.',
	// The refund and correction words and snackbars, approved by the owner 2026-11-20 (T1, T2, T4, T12, T15).
	savedRefund: 'Visszafizetés rögzítve.',
	savedCorrection: 'Korrekció rögzítve.',
	// The owner's topic 10 snackbars, built verbatim.
	savedCharge: 'Díj rögzítve.',
	savedDiscount: 'Kedvezmény rögzítve.',
	// The „Tétel rögzítése” dialog's first field and its four options (topic 10, the owner's words), with no
	// default unless only one type is allowed.
	typeField: 'Típus',
	entryIn: 'Befizetés',
	entryOut: 'Visszafizetés',
	entryCharge: 'Díj',
	entryDiscount: 'Kedvezmény',
	typeEmpty: 'Válassz típust.',
	// The correction dialog's direction (the lektor's form, approved by the owner, topic 10) and its message.
	directionField: 'Irány',
	directionIn: 'Befizetett összeg növelése',
	directionOut: 'Befizetett összeg csökkentése',
	directionEmpty: 'Válassz irányt.',
	// A charge's or a discount's title, which the participant sees: the label and hint are #209's lektor-approved
	// text, built verbatim by #217. [UNAPPROVED #209 T28]
	titleField: 'Megnevezés',
	titleHint: 'Ezt a jelentkező is látja.',
	// The empty-field message is approved by the owner.
	titleEmpty: 'Add meg a megnevezést.',
	// „Completed immediately” (the owner's addendum, topic 10): the checkboxes and their help are #209's
	// lektor-approved text, built verbatim by #217. [UNAPPROVED #209 T28]
	completedCharge: 'Azonnal befizetve',
	completedDiscount: 'Azonnal visszafizetve',
	completedChargeHelp: 'A díjjal együtt ugyanekkora befizetést is rögzít, így a tartozás nem változik.',
	completedDiscountHelp: 'A kedvezménnyel együtt ugyanekkora visszafizetést is rögzít, így a tartozás nem változik.',
	// The save button when both lines are saved (approved by the owner).
	saveTwo: '2 tétel rögzítése',
	// The snackbars when both lines are saved (approved by the owner).
	savedChargePaid: 'Díj és befizetés rögzítve.',
	savedDiscountRefund: 'Kedvezmény és visszafizetés rögzítve.',
	amountEmpty: 'Add meg az összeget.',
	amountBad: 'Nullánál nagyobb összeget adj meg.',
	dateEmpty: 'Add meg a dátumot.',
	dateFuture: 'A dátum nem lehet jövőbeli.',
	methodEmpty: 'Válassz fizetési módot.',
	payerEmpty: 'Válassz fizetőt.',
	saveFail: 'A mentés nem sikerült. Próbáld újra.',
};

/**
 * The manual confirmation (S20): the button, its two dialogs, the line that says who set it and the snackbars.
 * The decision's own labels („Visszaigazolás”, „Visszaigazolva”, „Nincs visszaigazolva”) come from the server and
 * are approved, and so are the rest: the set button and its dialog title (T3 of #213), the field „Megjegyzés” only
 * (its message „Add meg az indoklást.” is gone), the line under the tab, the snackbars, the message for a reason
 * over the limit. The re-confirm snackbar is gone: that unconfirm is disabled now. The help text of the disabled
 * unconfirm is the server's text (#213's T5a or T5b with the money view, T5c without it; the owner dropped the mail
 * sentence, T6, on 2026-11-27), not set here.
 */
export const CONFIRM = {
	set: 'Visszaigazolás befizetés nélkül',
	// The unconfirm button and its dialog title, approved by the owner 2026-11-20 (T24).
	unconfirm: 'Visszaigazolás visszavonása',
	reasonField: 'Megjegyzés', // the owner's 6.8 ruling: always „Megjegyzés”
	reasonTooLong: 'A megjegyzés legfeljebb 500 karakter lehet.',
	setLine: 'Befizetés nélkül visszaigazolta: %1$s, %2$s',
	setLineAnon: 'Befizetés nélkül visszaigazolva: %s',
	reasonLine: 'Megjegyzés: %s',
	saved: 'Befizetés nélküli visszaigazolás rögzítve.',
	unconfirmed: 'Visszaigazolás visszavonva.',
};

/**
 * The block of requests (slice B, "answer a request"): the heading, the state of each request, the buttons and the
 * answer dialog. The words are the owner's topic-12 words (kérelem, válasz, megválaszol). What is still open:
 * [UNAPPROVED T7] the buttons, [UNAPPROVED T8] the dialog's title, fields, the aid figures and the cap's line,
 * [UNAPPROVED T10] the full-offer warning, [UNAPPROVED T11] the missing award and [UNAPPROVED T1460] the line under
 * the aid amount box. The amount field says Ft whatever the currency (T8).
 */
/** The spoken text next to a „–” (not applicable), so a screen reader tells it from „Nem”. */
export const NOT_APPLICABLE_SPOKEN = 'Nem értelmezhető';

export const REQUESTS = {
	awaiting: 'Válaszra vár',
	approved: 'Jóváhagyva',
	refused: 'Elutasítva',
	award: 'Jóváhagyva (%s)',
	answer: 'Válasz',
	change: 'Válasz módosítása',
	// The two buttons' screen-reader names, naming the request: „Válasz: <kérelem>”. [UNAPPROVED T961] [UNAPPROVED T962]
	answerLabel: 'Válasz: %s',
	changeLabel: 'Válasz módosítása: %s',
	dialogTitle: 'Kérelem megválaszolása',
	answerField: 'Válasz',
	answerEmpty: 'Add meg a választ.',
	yes: 'Igen',
	no: 'Nem',
	amountField: 'Megítélt összeg (Ft)',
	// The aid figures the answer dialog shows (owner 2026-11-27, walkthrough 6.8); the dialog's text box, T8,
	// names them. [UNAPPROVED T8]
	figures: {
		full_price: 'Fizetendő összeg',
		can_pay: 'Befizetni vállalt összeg',
		asked: 'Kért támogatás',
		max_award: 'Legfeljebb megítélhető támogatás',
	},
	// The cap's line, the same sentence the act refuses with (T1131), shown under the amount.
	aidAbovePrice: 'A támogatás nem lehet több a fizetendő összegnél.',
	// The hint under the aid amount box, with any error: 0 is the „nem” of an aid request (owner 2026-11-30).
	// [UNAPPROVED T1460]
	zeroRefuses: '0 Ft megadásával elutasítod a kérelmet.',
	noteField: 'Megjegyzés',
	saved: 'Válasz rögzítve.',
	// [UNAPPROVED T8] the full offer's warning, in the lektor's words.
	full: 'Ennek az ajánlatnak már minden helye betelt. Ha igennel válaszolsz, a létszám túllépi a keretet.',
	awardEmpty: 'Add meg a megítélt összeget.',
	noteTooLong: 'A megjegyzés legfeljebb 500 karakter lehet.',
	// An inactive request's state: the same „–” as the grid's awaits column (Texts::NOT_APPLICABLE, T1120), which the
	// read does not carry to the panel.
	notApplicable: '–',
	// The „Kérelmek” tab with no request, in the pattern of the money tab's „Még nincs tétel.”. [UNAPPROVED T1308]
	none: 'Még nincs kérelem.',
};

/**
 * The four status acts of the detail panel (S39 on #247). Every visible string is unapproved until the owner ticks
 * its box (T700..T723, the renamed ones T953..T959), except the reused ones: „Mentés” and „Mégse” (MONEY), „Megjegyzés”
 * (CONFIRM) and the generic failure (MONEY.saveFail). The „full” warning and the server's refusals are shown with
 * the server's own text (the preview's `warnings`, the error's `message`) and are not here.
 */
export const STATUS_ACTS = {
	// The four buttons. [UNAPPROVED T700] [UNAPPROVED T703]; withdraw and remove are T953 and T954
	admit: 'Felvétel a várólistáról',
	withdraw: 'Megjelölés lemondottként', // [UNAPPROVED T953] J1
	remove: 'Megjelölés töröltként', // [UNAPPROVED T954] J2
	restore: 'Jelentkezés visszaállítása',
	// The dialog titles. [UNAPPROVED T704] [UNAPPROVED T707]; withdraw and remove are T955 and T956
	admitTitle: 'Jelentkezés felvétele a várólistáról',
	withdrawTitle: 'Megjelölés lemondottként', // [UNAPPROVED T955] J3
	removeTitle: 'Megjelölés töröltként', // [UNAPPROVED T956] J4
	restoreTitle: 'Jelentkezés visszaállítása',
	// What will happen. [UNAPPROVED T708] [UNAPPROVED T710] [UNAPPROVED T711]; withdraw is T957
	admitBody: 'A jelentkezés rögzített állapotba kerül.',
	withdrawBody: 'A jelentkezés lemondott állapotba kerül. A várólistáról senki sem kerül be automatikusan.', // [UNAPPROVED T957] J5 (J6, T710, keeps its word „törölt”)
	removeBody: 'A jelentkezés törölt állapotba kerül. A várólistáról senki sem kerül be automatikusan.',
	restoreBody: 'A jelentkezés rögzített állapotba kerül.',
	// Under the admit dialog's warning. [UNAPPROVED T713]
	serialEnd: 'A felvett jelentkező az utolsó sorszámot kapja.',
	// The snackbars. [UNAPPROVED T714] [UNAPPROVED T717]; withdraw and remove are T958 and T959
	admitted: 'Jelentkezés felvéve a várólistáról.',
	withdrawn: 'Jelentkezés lemondottként megjelölve.', // [UNAPPROVED T958] J7
	removed: 'Jelentkezés töröltként megjelölve.', // [UNAPPROVED T959] J8
	restored: 'Jelentkezés visszaállítva.',
	// The money section's heading (the earlier prototype's S16). [UNAPPROVED T718]
	moneyHeading: 'Pénzügyi hatás',
	// Under the money table of withdraw and remove (S23): nothing is paid back by the act. [UNAPPROVED T719]
	noAutomaticRefund: 'Nincs automatikus visszafizetés.',
	// The capacity line of a seat with a limit (S24): the pool's label, then `taken_after` and `limit` from the
	// preview's `seats`. „mentés után” as the money table's „Tartozás mentés után”. [UNAPPROVED T720]
	capacity: '%1$s – foglalt helyek mentés után: %2$d / %3$d',
	// The same line for a seat the server gives no label, so no dash starts it. [UNAPPROVED T723]
	capacityUnlabelled: 'Foglalt helyek mentés után: %1$d / %2$d',
	// The retention sentence under the money table of withdraw and remove, by the preview's `retention`
	// (the earlier prototype's S18 and S17). [UNAPPROVED T721] [UNAPPROVED T722]
	retentionAll: 'Az esemény a befizetett összeget teljes egészében megtartja.',
	retentionNone: 'Az esemény nem tartja meg a befizetett összeget.',
	// The deposit extension's rule `deposit`: at most the deposit of what was paid.
	retentionDeposit: 'Az esemény a befizetett összegből legfeljebb a foglaló összegét tartja meg.',
};

/**
 * Staff editing of a registration's field values (B5-2 on #249). Every string is unapproved until the owner ticks
 * its box (T230..T233), except the reused ones: „Mentés” and „Mégse” (MONEY), „Megjegyzés” and its length message
 * (CONFIRM, its length message), the generic failure (MONEY.saveFail), „Nincs válasz” (GRID.unanswered), „–” (an empty value, MONEY's
 * preview dash) and the „full” warning (the preview's `warnings`, the server's text). Server refusals are shown
 * with the server's own text.
 */
export const FIELDS = {
	// The button of a writable field. [UNAPPROVED T231]
	edit: 'Szerkesztés',
	// The button's screen-reader name, „Szerkesztés: <mező>”. [UNAPPROVED T233]
	editLabel: 'Szerkesztés: %s',
	// The snackbar after a save, also after an answer that changed nothing. [UNAPPROVED T232]
	saved: 'Az adat mentve.',
	// An empty value in the list (reused: the preview's dash).
	empty: '–',
	// The „Adatok” tab with no field, in the pattern of the money tab's „Még nincs tétel.”. [UNAPPROVED T1307]
	none: 'Nincs megjeleníthető adat.',
};
