# CHANGELOG BANK API (QONTO) FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## 3.4.24
FIX : The Qonto API is now always reached over IPv4, unless a proxy is set in Dolibarr. The firewall in front of it refuses the IPv6 addresses of some servers, and every request then failed with "Qonto API error HTTP 403 on /organization" although the API key was valid. The server must be able to reach the Internet over IPv4 (#74).

## 3.4.23
SEC : The attachments copied by an import were the ones whose ids the browser sent. A user with the module Create/pay permission could send the id of another attachment of the Qonto organization, for example the receipt of a salary, and find the file in the documents of the element just created. The module now asks Qonto for the transaction, once per import, and only copies the attachments that Qonto lists for it. The message of the import tells when the transaction could not be read or found in Qonto. The errors of the Qonto API are in the Dolibarr log.
SEC : Any file attached to a Qonto transaction was copied to the Dolibarr documents, whatever its type and its size: a page, a script or an SVG image could be stored there. Only PDF, PNG, JPEG and GIF files are now copied, when the extension, the type given by the server and the beginning of the file agree. The rest of the content is not checked. A file is limited to 30 MB. An import downloads 75 MB at most, failed downloads included, and writes 150 MB at most, as an attachment is copied to every invoice paid by the transaction. A file whose address has no extension gets the one of its type.
SEC : The files are only downloaded from the host Qonto serves them from, qonto.s3.eu-central-1.amazonaws.com, in https with a valid certificate and without redirection. If Qonto moves its files, the message of the import names the refused host: once checked, an administrator can allow it with the constant BANKIMPORTAPI_ATTACHMENT_HOSTS (host names separated by commas, in Home > Setup > Other Setup), without waiting for a new version. Without a proxy, the module also checks that the address of the host is a public one. With the proxy set in Dolibarr, the proxy resolves the host and this last check can't be made. The proxy variables of the environment are ignored for these files: if your server needs a proxy, set it in Dolibarr.
SEC : When a download failed, the message of the import showed the whole address of the file, whose signature gives access to it for 30 minutes. It now shows the name of the file and the reason only.
FIX : An attachment with the same name as a document of the element replaced it, and a copy that failed could leave it truncated. A document is never replaced any more: another file of the same name is stored beside it with a number (name-2.pdf), and the same file is not stored twice. A document gets its name once complete, by a hard link: the documents directory must be on a disk that supports them, and PHP must allow link(). Otherwise the attachment is not stored, and the message of the import says so.
FIX : An attachment that could not be copied stopped the copy of the next ones, and one that Qonto refused to give was left out without a word. The others are now copied, and the message of the import, which is still done, names each file that was not. It also names an element that could not be read again to receive the files. The copy also works when PHP does not allow fopen() on URLs (allow_url_fopen).
FIX : With PHP 8.5, each call to Qonto logged a deprecation of curl_close(), which is no longer called.

## 3.4.22
SEC : A user with the Read or Create/pay permission of the module could use it on bank accounts they may not see. The transactions page and the attachment links called Qonto with the API credentials of any account of the company, and the imports recorded payments on it, even for a user without the core permission to read bank accounts. Every import, the "link" dialog, the attachments, the transactions page and its "forget" action now check the account as the bank pages of Dolibarr do: it must exist in the entity, and the user must have the permission to read bank accounts. The imports, the "link" dialog and the attachments also refuse an account that is not linked to a bank API. Before upgrading, give the "read bank accounts" permission to the users of the module who don't have it. External users also need the bank and bankimportapi modules in the MAIN_MODULES_FOR_EXTERNAL setting, as for the bank pages.
SEC : The third party sent by the dialogs was not checked: a user limited to their own customers, or an external user, could list the unpaid invoices of any third party with their amounts, create invoices and credit notes for it, or pay its invoices. The module now only accepts the third parties that the user can see in Dolibarr, in the entity. The invoices to pay and the source invoice of a credit note must belong to the chosen third party (or, for customer invoices, to one of its subsidiaries when FACTURE_PAYMENTS_ON_SUBSIDIARY_COMPANIES is set), and the "link" dialog only lists and accepts the payments of third parties that the user can see, and, for customer payments with the same setting, those of their subsidiaries.
SEC : The projects, products, employees, loans, expense reports and payments received by the imports and the "link" dialog must now exist in the entity: those of another entity were accepted.
FIX : A malformed amount was accepted and cut at its first invalid character ("12abc" was recorded as 12.00), as the check could never fail. The amount of the transaction, the amounts without VAT and of VAT, the interest and insurance of a loan and the amounts paid on each invoice are now refused when they are not numbers. An interest or an insurance typed "0,00" is now accepted as zero.
FIX : The menu entry of each bank account was a link even for a user whom the transactions page refuses. It now needs the Read permission of the module and the permission to read bank accounts, like the page. Menu entries are only written when the module is enabled: after upgrading, disable then enable the module again to apply this.
FIX : Paying several invoices at once could be refused although their amounts add up to the transaction, because of the rounding of decimal numbers in PHP with some values of its "precision" setting. The amounts are now rounded to the number of decimals set for the totals in Dolibarr (MAIN_MAX_DECIMALS_TOT, 2 by default), like the payments that Dolibarr records, before they are added and compared. Amounts typed with more decimals, whose payments would not add up to the transaction, are refused.

## 3.4.21
FIX : The transactions page did not translate its messages when the IBAN of the Dolibarr bank account is empty or matches no account of the Qonto organisation, and sent a request without an IBAN when the organisation has no account. These messages are now translated, and nothing is asked to Qonto without an IBAN. The rule itself is unchanged: the IBAN is required, even when the organisation has a single account, because it is what keeps the transactions of another organisation out of a bank account whose API key is the wrong one.
FIX : An IBAN typed in lowercase, or pasted with non-breaking spaces, was not recognised as the one of the Qonto account.
FIX : "Create and pay" a salary stopped without an answer when the database refused the payment, and the dialog showed no message. When the payment was created without its bank line, the import was reported as done and the transaction marked as imported. In both cases nothing is written any more, and the dialog shows an error; the detail is in the Dolibarr log.
FIX : "Pay invoices" of a customer answered "Error SQL" when Dolibarr is set to pay the invoices of the subsidiaries too (FACTURE_PAYMENTS_ON_SUBSIDIARY_COMPANIES). They are now listed, with the name of the subsidiary. This name was repeated on every invoice of the customer itself: it is now only shown for a subsidiary.
FIX : The "link" dialog showed every payment with a minus sign, the customer payments, the donations and the miscellaneous payments received included. Only the payments made have one now. For a miscellaneous payment, the dialog also offered the payments received for a debit, and the payments made for a credit, when their amounts were the same: only those of the direction of the transaction are listed, and linking another one is refused.
FIX : "Pay invoices" of a vendor, for an invoice in a foreign currency: the amounts already paid and remaining in this currency left out the credit notes and the deposits used on the invoice, while the amount proposed for the payment deducted them. They now show the same amounts as Dolibarr.
FIX : The expense report dialog was always empty on a Dolibarr whose tables do not have the default "llx_" prefix. A failed query is now reported in the dialog instead of showing an empty list.
FIX : "Create and pay" a vendor invoice, a vendor credit note or a customer invoice, the lists of invoices of the dialogs, the expense report dialog and the setup page read variables and settings that did not exist, which filled the PHP log with warnings. The elements created, their amounts and their VAT are the same as before.
FIX : Importing the payment of an expense report wrote a PHP warning ("Undefined array key") in the log, because the import read a third party field that the expense report dialog does not have.

## 3.4.20
SEC : Stored cross-site scripting through the Qonto transactions. The label and the reference of a transaction are written by the counterparty (merchant name, transfer reference), without any Dolibarr account, and the transactions page printed them, like the other Qonto values, without escaping them: they could run script in the session of the user looking at the list, with that user's permissions. Every value of a transaction is now escaped in the table, in the hidden fields the dialogs read, and in the data given to the page scripts. They are shown, and sent back to the import, exactly as Qonto sends them, a literal "&eacute;" included.
SEC : The same applied to Dolibarr data shown in the dialogs: the vendor reference of an invoice, the reference of the source invoice of a credit note, the label of a VAT or various payment to link to, the reference of an existing supplier or customer payment, the label of a loan and the reference of an expense report, which a user allowed to create these elements could fill with markup. These values are shown exactly as stored. The error messages returned by an import, which can quote what was typed, are escaped too, and an answer of the server that is not the expected one is shown as plain text, without being read as HTML.
SEC : The settings of the module were printed without escaping on its setup page and on the transactions page, as was the address of the setup page in its links and forms: an administrator could leave script there for another one. They are now escaped.
SEC : The label of a bank account linked to the API was printed as HTML in the left menu of the bank module, for every user who sees that menu: a user allowed to modify bank accounts could run script in their sessions. Disable and enable the module again, as the menu entries are only rebuilt then.

## 3.4.19
FIX : Each time the module was enabled, every user and group with the Read permission also received the Create/pay permission, even when an administrator had removed it. It is now granted only once, when upgrading from a version older than 2.30, which did not have this permission. Versions 2.30 to 3.4.18 already gave it at each activation: check who holds Create/pay, and remove it from the users who must only see the transactions.

## 3.4.18
SEC : The Qonto API login and secret key were extrafields of the bank account. Dolibarr decrypts such a key each time it loads the account, so it was given in clear to any user or application with the core permission to read bank accounts: in the answers of the REST API (GET bankaccounts), in the HTML of the bank account card (hidden behind the stars, depending on the Dolibarr version) and in the substitution variables of emails and documents. They are now kept in a table of the module, with the key encrypted, and set on the module setup page by administrators only. The key is never sent back to the browser. Disable and enable the module again: the existing credentials are moved to the table, then the ID API and KEY API fields of the bank accounts are deleted. An older version of the module can't read them any more, so back up the llx_bank_account_extrafields table before. Then generate a new secret key in Qonto, as the current one may have been read, and set it on the setup page.

## 3.4.17
FIX : The module read the organization and its bank accounts from GET /v2/organizations/{slug}, which Qonto retires on 1 February 2027: from that date it answers 410 Gone, and no transaction could be listed or imported any more. It now uses GET /v2/organization, which returns the same organization and Qonto bank accounts for the same API key.

## 3.4.16
FIX : "Create and pay" a vendor invoice, a vendor credit note or a customer invoice with VAT gave its line a VAT rate computed from the amounts and rounded to one decimal. As the VAT is rounded to the cent, small amounts got rates that exist nowhere: 19.8 % for a toll of 2.00 with 0.33 of VAT, 28.6 % for 0.09 with 0.02. The rate is now recognized among the active VAT rates of the dictionary for the country of the company: the one whose VAT on the amount without VAT is the closest to the VAT received, within one cent, and the highest one on a tie. For vendor invoices and credit notes, the core then computes the line from the amount of the transaction at that rate, as for an invoice entered by hand, so its VAT can differ by one cent from the one shown in the dialog (14.37 with 2.40 of VAT gives 11.98 + 2.39). When no rate of the dictionary is that close, for a foreign VAT or a receipt with several rates, the rate is still computed from the amounts. A VAT equal to the amount of the transaction is now refused: it stopped the import with a division by zero.
FIX : "Create and pay" a customer invoice created its line from a unit price without VAT rounded to the cent, so the total with VAT computed by the core could differ by one cent from the amount of the transaction (13.23 became 13.22, 100.05 became 100.06), and the invoice stayed partly paid. The line is now created from the amount of the transaction with VAT, as for vendor invoices and credit notes since 3.4.15.

## 3.4.15
FIX : "Create and pay" a vendor invoice or a vendor credit note with VAT counted the amount of the transaction, which includes the VAT, as the amount without VAT, then added the VAT on top: the invoice total was higher than the payment, and the invoice stayed partly paid. The amount of the transaction is now passed as the total with VAT, so the core derives the amount without VAT and the VAT from it, and the payment pays the invoice in full. The module never told the core which kind of price it passed; Dolibarr 19 computed from the total with VAT in that case, Dolibarr 20 and later compute from the amount without VAT.

## 3.4.14
FIX : Deleting in Dolibarr a payment created or linked by an import left its Qonto transaction marked as imported, with a link to a payment that no longer exists: it could not be imported again without the "forget" action. When the bank line of the payment is deleted, the module now forgets the import of its transaction, which can be imported again. A VAT paid in several times keeps its marks while one of its payments remains, since they can't be told apart. The core keeps the bank line of a deleted expense report payment, so its transaction stays imported too.

## 3.4.13
FIX : Imports were not atomic (#36): when a step failed, the steps before it stayed, for example a validated invoice and its payment without bank line, and the transaction was not marked as imported, so it could be imported again. Each import now runs in one database transaction: if any step fails, nothing is written. Two simultaneous imports of the same transaction from two sessions also left the elements of the second one: it is now rolled back entirely and reports the transaction as already imported. The Qonto attachments are copied once the import is committed, since files can't be rolled back: a failed copy no longer cancels the import and is reported with it.

## 3.4.12
FIX : Untranslated messages (#43). About 30 keys used by the module were defined in none of its languages, so Dolibarr showed the raw key: the statement field said "ReleveRef", the "forget" icon "ForgetImport", the options of the "link" dialog "paymentCustomer", "payment_salary" and so on, and most error messages of the import endpoints were keys. Three keys had typos ("ReleveNoot defined", "InsurancetNotValid", and an amount mismatch message with the amounts glued into the key): they are fixed, and the amount mismatch now shows the amounts paid and the amount of the transaction. The en_US, fr_FR, de_DE and es_ES files now hold the same 102 keys, the keys used nowhere are removed, and their texts are corrected (fr_FR had a Spanish line). de_DE had only 65 keys and is complete now. The pages also load the core language files of the labels they borrow from the core (payment method, bank, balance, credit, debit, customer, invoice ref., deposit, donation, multicurrency amounts), which were shown as keys. The select of the "link" dialog was labelled "Expense report": it is now labelled "Link to". The invoice lists answered "EmptyBankid" when the third party was missing: they now say that the vendor or customer is not valid. A missing payment method erased the other error messages of the same import: it is now added to them.
FIX : Leftovers of the ModuleBuilder template (#43). sql/llx_bankimportapi_myobject_extrafields.key.sql added an index to a table that does not exist at each activation of the module: it is removed. class/importedline.class.php keeps only what the module uses (create, fetch, update, delete), without the template methods that were never called, and no longer declares extrafields, which the module has no table for. The \file and \brief headers of the AJAX endpoints now name their own file and purpose, and the placeholder copyright lines name the original author.

## 3.4.11
FIX : The transactions list showed the emission date of each transaction while the period is filtered on its settlement date (#56): a card payment settled the day after was missing from the period of the date it showed. The list now shows the settlement date, the one that counts (a transaction can still be cancelled before it settles), and the bank statement name is taken from its month. The bank line keeps the emission date as operation date and the settlement date as value date.

## 3.4.10
SEC : The AJAX endpoints of the module disabled the CSRF check of the core (NOCSRFCHECK) (#52). Only the SameSite=Lax session cookie protected them: a page of the same site (another subdomain, for example) opened by a logged-in user could create, pay, link and reconcile in their name. The core check now applies to every endpoint, and the endpoints that create, pay or link also check the token themselves, so a wrong token is refused even when the core check is disabled. The page and its dialogs send the current token on each call (the payments list sent none), and the endpoints no longer renew it, so it stays valid with MAIN_SECURITY_CSRF_TOKEN_RENEWAL_ON_EACH_CALL. The "pay invoices" dialogs also send it to the core compta/ajaxpayment.php, which refused them without it: the automatic calculation of the amounts works again.
SEC : The supplier invoices list of the credit note dialog returned the database error message to the browser. The error now goes to the Dolibarr log, as in the other lists.

## 3.4.9
FIX : The same Qonto transaction could be imported twice (#37): a double click, two tabs, two users or a retry after a slow answer created two payments and two bank lines. Every import endpoint now checks, before any write, that the transaction is not imported yet on the bank account, and refuses it with a clear message. The Import button of the dialogs is disabled during the request. A unique key on (fk_bank, ref) of llx_bankimportapi_importedline now guarantees one mark per transaction and bank account: if a transaction was already imported twice, its first mark is kept and the extra marks are renamed (ref followed by -duplicate- and their id) so the key can be created; they stay in the table with the id of the duplicate element, which can be checked and deleted by hand. The redundant index on rowid is dropped. Disable and enable the module again to apply these database changes.
FIX : Some import failures were not detected (#39). A negative error code went unnoticed when paying an expense report or a loan, because of the precedence of ! over > in the tests. The bank line of a loan payment was added even when the payment could not be created. "Create and pay" a VAT recorded the import without reference, so its link showed nothing: the VAT id is now recorded (imports done before keep an empty reference). rapprocher() and addImportedLine() returned 1 on success and an array on failure, which gave a PHP warning on every import and an "Array" message on failure: they now always return an array, with the error messages of the object.

## 3.4.8
FIX : The transactions of the end date of the period were never listed (#38): Qonto was asked for the transactions settled until 00:00 of that day. It now gets the end of the end date (23:59:59), and the current time when no end date is chosen. The default period (BANKIMPORTAPI_PERIOD_SHOWED_DAYS, 45 days) now starts at the beginning of its first day instead of the time the page was opened.

## 3.4.7
FIX : "Create and pay a salary" was unusable on Dolibarr 21 and later: the employee field showed "Error bad param $morefilter" (#42), because these versions only accept the universal search filter syntax in select_dolusers(). The dialog now uses (u.employee:=:1) from Dolibarr 21, and keeps the SQL filter for older versions. The salary also never got the employee's reference salary: the endpoint read the employee id from a POST parameter that the dialog does not send.

## 3.4.6
FIX : Paying an expense report from a transaction always failed with ErrorBadValueForParameterCreatePaymentExpenseReport (#41): the module set the payment date in $datepaid, while the core requires $datep. The payment now gets the transaction time as a timestamp. The payment amount was also assigned to the user making the import instead of the employee of the expense report, so the bank line would have been linked to the wrong user: it is now assigned to the employee, as the core does.

## 3.4.5
FIX : Dates of the elements and payments created from a transaction (#40). The VAT, salary, loan payment, customer invoice, vendor invoice and credit note endpoints gave the core 'Y-m-d H:i:s' strings, as the social contributions did before 3.4.2. With a payment term, a customer invoice got a due date in January 1970, because the core adds the term days to the invoice date. The core also reads such a string as GMT, so an import made late in the evening could date the element, its payment and its bank line the next day. They now get timestamps: the transaction time for operation and payment dates, and noon of the chosen day for the dates entered in the dialogs, as the core forms do. The salary payment date was also taken from an undefined variable.

## 3.4.4
SEC : The statement name typed in the import dialogs was concatenated into the SQL query that reconciles the bank line (rapprocher() in lib/bankimportapi.lib.php). A user with the module Create/pay permission could rewrite any column of any bank line, of every bank account, or copy data from other tables into it with a subquery. The line is now reconciled by the core (AccountLine::update_conciliation()), which escapes the statement name, records who reconciled the line and applies the BANK_STATEMENT_REGEX_RULE setting.
SEC : The "forget" action of the transactions page deletes the "imported" mark of a transaction, so that it can be imported again. It was a plain link that only needed the Read permission and no CSRF token: a link opened by a logged-in user could delete marks, and the transactions could then be imported twice. It now requires the Create/pay permission and the CSRF token, carried by the links of the page and of the import results, which are only shown to users with that permission. The transaction id is escaped in the query, and the page stops right after the redirection instead of loading the transactions again.

## 3.4.3
FIX : The transactions page only listed the first page of the Qonto API response, so a period with more than 100 transactions lost the oldest ones: they could not be imported, linked or reconciled from the module, and the Credit / Debit totals left them out, with nothing on screen to tell. The module now reads every page (100 transactions each, newest first) and lists each transaction once, even when one is settled while the pages are read. Reading stops after 50 pages (5,000 transactions): the page then keeps the most recent ones and shows a warning to choose a shorter period.

## 3.4.2
FIX : Social contributions. "Create and pay" failed on Dolibarr 23 with "Incorrect date value: '' for column periode", because the core now reads the period from $period and the module only set $periode: both are set now. The contribution, its due date and its payment were given 'Y-m-d H:i:s' strings, which the core reads as GMT and completes with the current time, so an import made late in the evening was dated the next day: they now get timestamps, as the invoice endpoints do. "Reconcile" looked for the payment's bank line with the type of a salary payment: it reconciled the bank line of a salary payment that happened to have the same id, or silently did nothing. It now uses the payment's own bank line (payment_sc). The link shown for an imported social contribution opened the contribution whose id equals the payment id (another contribution, or none): "create and pay" and "link" both store the payment id, and the link now opens that payment.

## 3.4.1
SEC : When Qonto could not return an attachment, lib/ajax_get_attachement_url.php sent the whole bankApi object back to the browser, including the decrypted Qonto API secret key, the API login and the public properties of the database handler. Any user with the module Read permission could get the key by asking for an attachment that does not exist, and a failed attachment display also printed it in the browser console. The endpoint now reads its parameters with GETPOST and only returns the attachment URL or an error message, bankApi::getFile() returns false on any error, and the API credentials are private properties of bankApi. If users you don't fully trust had the Read permission, generate a new secret key in Qonto and update KEY API on your bank accounts.

## 3.4
NEW : Setting "Allow creating new elements" (BANKIMPORTAPI_ALLOW_CREATE, on by default). Set to 0 to hide the "create and pay" actions (customer invoice, credit note, vendor invoice, VAT, salary, social/fiscal tax) and only pay or link existing elements. When off, the matching AJAX endpoints refuse requests too.

## 3.3
FIX : The "Default project" setting only listed projects without a third party, on the setup page and in the import dialogs (create & pay vendor/customer invoice, credit note, charge, salary), because the project selector was filtered on an undefined third party. All open projects are now listed, so the default project can be chosen and is pre-selected. Removed the "Only show opened projects" setting, which had no effect (closed projects were always hidden), plus dead setup code (list of prefixes, default payment types) and the unused listSelectProject() helper. On re-activation the module deletes the BANKIMPORTAPI_ONLY_OPENED_PROJECTS and BANKIMPORTAPI_LIST_PREFIXES constants.

## 3.2.1
FIX : Saving a new KEY API on a bank account crashed with PHP 8 (TypeError "Cannot access offset of type string on string" in CommonObject::insertExtraFields), because the key_api password extrafield had an empty param. On re-activation the module now sets a valid param: on Dolibarr 19+ the key is stored encrypted (dolcrypt) and existing keys stored in clear are encrypted, on older versions it is kept as is. The key_api column is widened to 255 characters for the encrypted value.

## 3.2
SEC : Hardened diagnostic output. The transactions page and AJAX endpoints no longer dump internal objects to the browser: debug mode (BANKIMPORTAPI_DEV_MODE=1) now masks the API secret key and leaves out the database handler, an empty period shows "No transaction in the selected period", an IBAN not found in Qonto shows a plain error instead of dumping the organization, and an SQL error in ajax_get_payments_list.php is logged instead of printed. API error messages are HTML-escaped.

## 3.1
SEC : Removed all third-party PHP code. lib/oauth-api (an unused phpclasses OAuth library whose ~70 demo scripts were reachable from the web without Dolibarr authentication) is deleted. The tavux/qonto-php library and its vendored Guzzle 6.5.2 / psr7 1.6.1 stack (affected by multiple security advisories, none fixed in Guzzle 6 or psr7 1.x) are replaced by a small built-in client, class/qontoclient.class.php, using PHP curl (HTTPS only, certificate verification, no redirects, timeouts, Dolibarr proxy settings). lib/vendor, lib/composer.json and lib/composer.lock are removed.

## 3.0
FEAT : CSV statement import removed, the module now only works with bank APIs (Qonto). Removed loadcsv.php, the csvlines class/table, the CSV-only constants and translations, and the CSV fallback and delete-CSV-line action on the transactions page. The bank menu now only lists bank accounts with a BANK API configured. On re-activation the module drops llx_bankimportapi_csvlines and the BANKIMPORTAPI_DATE_FORMAT / AMOUNT_FORMAT / PAYMENTMODE_FORMAT / PAYMENT_MODE_TRANSLATION_TAB constants (back up that table first if you still need CSV lines). Module renamed to "Bank API (Qonto)" with a new description; README rewritten.

## 2.34
FIX : Linking a bank transaction to an existing VAT payment found nothing when the VAT declaration was paid later or in several payments. The search now looks at VAT payments (llx_payment_vat, amount and payment date) and links their declaration, instead of matching the declaration amount and date. Also fixed undefined $htmlList / $retour['message'] warnings in ajax_get_payments_list.php.

## 2.33
FIX : PHP warnings when paying invoices: $atleastonepaymentnotnull and $amounts were not initialised in ajax_import_p_ffour.php / ajax_import_p_fclient.php, and supplier payments did not fill the per-invoice multicurrency_code / multicurrency_tx arrays read by PaiementFourn::create() ("Undefined array key" in paiementfourn.class.php).

## 2.32
FIX : Closed (inactive) suppliers and customers were listed in the thirdparty dropdowns of the pay / create-and-pay / credit note dialogs (unless COMPANY_HIDE_INACTIVE_IN_COMBOBOX was enabled). The select_company() filters now also require s.status = 1.

## 2.31
FIX : Arrow to quick-copy "remain to pay" into "paid amount" was missing since Dolibarr v20+/23.0.3. Dolibarr's img_picto() no longer falls back to the legacy 'rightarrow.png' image for a bare 'rightarrow' picto name (it now always tries to render a FontAwesome icon instead), so the icon silently rendered empty. Now calls img_picto("Auto fill", 'rightarrow.png') with the explicit .png extension, matching what Dolibarr's own native "add payment" page (compta/paiement.php) still does today, and moved the AutoFillAmout class/data attributes onto a wrapping button so the icon markup stays identical to core's.

## 2.30
FIX : Security - enforce access control on all AJAX endpoints (were reachable by any authenticated user). Added a dedicated 'write' permission for create/pay/reconcile/link endpoints, kept 'read' for list endpoints, via a shared guard (lib/security_ajax.inc.php). Existing 'read' holders are auto-granted 'write' on module upgrade.

## 2.29
FIX : Security - hide Qonto API secret key from bank account lists (key_api extrafield changed to 'password' type and no longer displayed in lists, existing installs migrated on module upgrade)

## 2.28
FIX : update compatibility for version 20 of Dolibarr

## 2.27
FIX : ajax_get_payments_list.php daterequest need Y-m-d H:i:s format on SQL
FIX : When modal link manu is open, reset list to initial value "no_link"
NEW : When getting list of payment from link modal, we add a sign before the amount '-' for debit and '' for credit

## 2.26
FIX : Correct ajax_import_c_p_salary.php change method paiement-> create() to adapt for Dolibarr V19

## 2.25
FIX : CSRF token issue on POST to import CSV file

## 2.24
NEW : Add card number details (4 last digits) next to card

## 2.23
FIX : Enable payment various credit to link a line
FIX : The button "LINK" did not appears when no_link was selected

## 2.22
FIX : Qonto.eu is not working anymore, change to qonto.com for API URL

## 2.21
FIX : Add more code on ajax_import_c_p_ffour.php to see error if error is_array..

## 2.20
FIX : Hide PHP warnings

## 2.19
NEW : if many accounts on Qonto, we find accound by IBAN

## 2.18
NEW : compatible with V17
NEW : create credit note directly from dolimport
NEW : allow to disable warning icon if VAT not defined 
FIX : expense report user linked with payment was not correct
FIX : Create and pay invoice : fatal error to gettimestamp on bool, more tests are done to check dates formats

## 2.17
FIX : Allow use of Dolibarr V.16.0.x

## 2.16
FIX : UTF8 decode when showing table before import

## 2.15
FIX : import CSV with date format dd.mm.yyyy was not working

## 2.14
FIX : on ajax_import_p_ffour.php, use strval() to compare double value -> double values have floating point and can't be compared directly

## 2.13
NEW : When error AmountNotEgualAsInvoices appears, the value of amount and invoices is shown

## 2.12
FIX : vat dont link vat table and vat payment

## 2.11
FIX : Salary paiement didnt add payment to bank

## 2.10
FIX : For simple link of element, do not check if payment mode is present (ajax_link_manu.php)

## 2.9
FIX : Add error fopen to check what is the issue

## 2.8
FIX : Add error management

## 2.7
FIX : File transfer is working when using "create and paye provider invoices"
NEW : Debug mode value 2 allow to debug file transfer issue

## 2.6
NEW : It is possible to add account number of Qonto
NEW : Debug mode to see qonto response about organisation

## 2.5
NEW : Compatibility with POSTGRE

## 2.4
FIX : Impossible to pay salaries after update dolibarr v14

## 2.3
NEW : Show total of credit and total of debit of Qonto lines
FIX : List of user is not displayed correctly (pay salarie)

## 2.2
NEW : Allow to delete only one CSV line imported

## 2.0
NEW : Icon show if VAT had been imported

## 1.9
FIX : Project is shown only if project module is enable
FIX : Project is not required

## 1.7
FIX : Change precision of VAT value

## 1.6
FIX : Change calcul to evaluate php limite of post Variables
FIX : Issue with SQL MODE "ONLY_FULL_GROUP_BY"

## 1.5
Allow transfert of files from QONTO to DOLIBARR

## 1.0
Initial version