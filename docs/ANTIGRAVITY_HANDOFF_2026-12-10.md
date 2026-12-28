# Shade ERP — Antigravity handoff

১০ ডিসেম্বর ২০২৬ · মূল workspace `C:\laragon\www\glad-erp` · মালিকের সঙ্গে বাংলায় কথা বলুন।

## ব্যবসার লক্ষ্য

একটি কোম্পানির একাধিক গুদামের জন্য অনলাইন ERP। একজন ব্যবহারকারী তার অনুমোদিত গুদাম ও কাজ অনুযায়ী পণ্য গ্রহণ, সরবরাহ, বিল ও হিসাব পরিচালনা করবেন। ব্যবহারকারী যে সংখ্যাটি Balance Sheet-এ দেখবেন, সেটি Trial Balance, সংশ্লিষ্ট খাত, জার্নাল এবং মূল বিল বা ভাউচার পর্যন্ত অনুসরণ করা যাবে। BDT, Asia/Dhaka, জুলাই–জুন অর্থবছর। রেফারেন্স সফটওয়্যারের SAR অঙ্ক বা অনুমতি Shade ERP-র ডিফল্ট হিসেবে নেবেন না।

## নতুন workspace-এ কী দেবেন

- শুরুতে এই ফাইল, `AGENTS.md`, `docs/MASTER_IMPLEMENTATION_PLAN.md`, `docs/MASTER_MODULE_STATUS.md`, `docs/ERP_BUSINESS_RULES.md`, `docs/ERP_OPEN_QUESTIONS.md` এবং `docs/AUTH_ACCESS_CONTRACT.md`। `docs/PROJECT_HANDOFF_2026-11-28.md` আগের ইতিহাস। পুরোনো status-এর পাশে বর্তমান সোর্স এবং পরের তারিখের নির্দিষ্ট প্রমাণ মিলিয়ে নিন।
- সংস্করণ ও প্রকৃত কাজ বোঝার জন্য বর্তমান working copy থেকে পর্যালোচিত `app/`, `routes/`, `resources/`, `database/migrations/`, `tests/`, `bootstrap/app.php`, provider registration, প্রাসঙ্গিক পর্যালোচিত `config/*.php`, `phpunit.xml`, Composer ও npm manifest/lockfiles দিন। শুধু পুরোনো Git commit নিলে সাম্প্রতিক স্থানীয় কাজ বাদ পড়তে পারে।
- প্রিভিউয়ের জন্য `public/shade-preview.html`, `serve-preview.cjs` এবং HTML-এ উল্লেখিত স্থানীয় stylesheet দিন। জার্নাল ও রিপোর্টের নমুনা এখানে। প্রকৃত Laravel screens আছে `resources/views/`-এ।
- উদাহরণ ফর্মে কাল্পনিক নাম ও অঙ্ক ব্যবহার করুন। সবচেয়ে কার্যকর নমুনা একটি Purchase Order, Goods Receipt, Supplier Bill, Payment Voucher এবং তাদের প্রত্যাশিত ledger ও supplier statement। নিজের Chart of Accounts থাকলে শুধু অনুমোদিত code/name/type ও mapping দিন।
- শেয়ার করার কপি থেকে সব বাস্তব environment file (বিশেষ করে `.env` ও `.env.testing`), password/token, private key, `.npmrc`-এর ব্যক্তিগত সেটিং, logs, caches, session files, database dump, backup, প্রকৃত গ্রাহক/সরবরাহকারীর তথ্য ও `.git` ইতিহাস বাদ দিন। `vendor/` ও `node_modules/` হ্যান্ডঅফের জন্য প্রয়োজন নেই। সংযুক্ত screenshot-এর browser tabs ও ব্যক্তিগত তথ্য crop করুন। স্যানিটাইজ করা উৎসই দিন।

## অগ্রগতির প্রমাণ

| ক্ষেত্র | নতুন AI কী থেকে শুরু করবে | যাচাইয়ের সীমা |
|---|---|---|
| ভিত্তি ও access | PHP 8.3, Laravel 13, Livewire 4, Blade, Tailwind, Fortify। account/invitation, MFA, user administration ও warehouse scope-এর source ও tests দেখুন। | এই হ্যান্ডঅফে বাস্তব login, email, MFA বা protected route-এর acceptance প্রতিষ্ঠিত হয়নি। |
| Master ও inventory | Product, Category, Brand, Warehouse, Customer, Supplier, Opening Stock, quantity/posting ও warehouse access-এর source খুঁজুন। | migration file থাকা আর database-এ তার কার্যকারিতা আলাদা প্রমাণ। |
| Purchase ও Sales | Order, Goods Receipt/Delivery, review, partial fulfilment, bill allocations; বিশেষ করে `app/TradeFulfilmentDraftService.php` ও `routes/trade-fulfilment-drafts.php`। | route bundle কোথায় এবং কী শর্তে load হয় পরীক্ষা করুন। |
| Supplier Bill | Saved draft, invoice number/date, exact search, order/warehouse/supplier scope, receipt-line quantity ও unit price, review ও subtotal comparison। | কর, ছাড়, payable এবং payment allocation-এর চূড়ান্ত নিয়ম বাকি। Approved document বা rounding preview একা payable তৈরি করে না। |
| Accounting source | `app/JournalBalance.php`, `app/Http/JournalDraftReviewController.php`, `routes/ledger-accounts.php`, ledger account ও journal draft migrations। | draft save, approved posting, immutable ledger ও posted reports পৃথক ক্ষমতা। প্রতিটির বাস্তব entry point যাচাই করুন। |
| Accounting preview | Chart of Accounts, Journal Entry, Account Statement, Movement Trial Balance, Profit & Loss, Balance Sheet, নগদ বই, cash/bank transfer reconciliation, cash-flow classification/split ও source drilldown। এক-বিলের Supplier Payment UI-ও আছে। | Edge-এ নির্দিষ্ট synthetic scenarios যাচাই হয়েছিল। ডেটা page memory-তে থাকে। Refresh-এ মুছে যায়। এগুলো production ledger বা settlements-এর প্রমাণ নয়। |

**ব্রাউজারের পরিচিত উদাহরণ।** ১,০০০ টাকা নগদ বিক্রি ও ২৫০.৫০ টাকা নগদ খরচে cash এবং profit উভয়ই ৭৪৯.৫০, Balance Sheet difference ০। নগদ থেকে ব্যাংকে ৩০০.৫০ সরালে সম্মিলিত cash/bank balance একই থাকে। ৪,০০০ টাকার বহির্গমনের ১,০০০.৫০ পরিচালনে ও ২,০০০ বিনিয়োগে দিলে অশ্রেণিবদ্ধ থাকে ৯৯৯.৫০। এগুলো আচরণের উদাহরণ হিসেবে পুনর্ব্যবহার করুন।

## মালিকের অনুমোদিত নিয়মের সংক্ষিপ্তসার

- Administrator নতুন user তৈরি করেন। Pending account single-use ২৪ ঘণ্টার invitation-এ password সেট করে Active হয়, তারপর নতুন login লাগে। Resend পুরোনো invitation বাতিল করে। Disable করলে পরের protected request-এ access বন্ধ। Password reset দিয়ে reactivation হয় না। প্রথম administrator-এর জন্য private provisioning। Admin নাম থেকেই সব permission দেওয়া যাবে না।
- এক user একাধিক warehouse পেতে পারেন। অনুমোদিত administrator assignment বদলান। প্রত্যাহারের পরের protected request থেকেই সেটি কার্যকর। Master-data, warehouse assignment এবং Opening Stock-এর সীমিত permission-গুলো আলাদা। নতুন posting/reversal/export অধিকার অনুমান করবেন না।
- Product/Warehouse/Customer/Supplier-এর code স্থির ও পুনর্ব্যবহারযোগ্য নয়। Customer ও Supplier আলাদা। Category এক স্তরের, Product-এ সর্বোচ্চ একটি optional Category ও Brand। Stock quantity সর্বোচ্চ ছয় দশমিক, অতিরিক্ত ঘর প্রত্যাখ্যান, প্রতি Product-এ এক stockkeeping unit।
- Purchase Order → Goods Receipt → Supplier Bill → Payment এবং Sales Order → Delivery → Sales Invoice → Customer Receipt আলাদা documents। Order প্রতি একটি warehouse। Partial receipt/delivery অনুমোদিত। Order-এর বেশি fulfilment নিষিদ্ধ। Approval আর posting-এর আলাদা অনুমতি ও প্রভাব।
- Order ও fulfilment review-তে creator/latest editor/submitter নিজের document approve করতে পারেন না। Submitted document সংশোধনে draft-এ ফেরত ও নতুন review প্রয়োজন। Stock posting-এ retry করলে দ্বিতীয়বার stock বদলাবে না। Sales-এর সরবরাহকৃত quantity একই warehouse/order line-এর চূড়ান্ত Delivery stock issue থেকে গণ্য হয়।
- Supplier invoice থেকে প্রতি stock unit-এর BDT দাম draft-এ নেওয়া যায়, সর্বোচ্চ ১২ পূর্ণসংখ্যা ও ৬ দশমিক। Bill subtotal শেষে নাকি প্রতি লাইনে round হবে, মালিক সিদ্ধান্ত স্থগিত রেখেছেন। শূন্যদাম, tax/AIT, discount, final payable, advance ও multi-bill settlement চূড়ান্ত ধরে নেবেন না।

## বর্তমান execution সীমা

**PHASE 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** বর্তমান কাজ চালানোর ভিত্তি source-only। পুরোনো একবারের অনুমোদন নতুন agent-এর execution অনুমোদন নয়। প্রথম পর্যালোচনায় application boot, PHP/Composer/Artisan/PHPUnit/Pint, build, migration, DB query, service startup, deployment বা বাস্তব environment file access করবেন না। স্থানীয় source inspection দিয়ে শুরু করুন। নির্দিষ্ট পরীক্ষা দরকার হলে লক্ষ্য, command/suite ও side effects জানিয়ে অনুমোদন নিন।

ইতিহাসে আলাদা test cluster-এর OS mapping, restricted-role login ও দুটি psql probe সফল হয়েছিল। Production 5432 নিষিদ্ধ। 55432 শুধু নির্দিষ্ট isolated test operations-এর জন্য ব্যবহৃত হয়েছিল। শেষ রিপোর্ট করা fixed Laravel connectivity test ব্যর্থ, কারণ অনির্ণীত; service তখন বন্ধ করা হয়েছিল। NAT completeness অজানা। বর্তমান service state এই হ্যান্ডঅফে মাপা হয়নি। Development fallback, test guard bypass বা connectivity credential দিয়ে migrations চালানো যাবে না। মালিক database execution স্থগিত রেখে source কাজ বেছে নিয়েছেন।

## পরের কাজের ক্রম

1. **Supplier Bill → Payable।** Bill review থেকে কাগজের supplier invoice, receipt quantities, exact line prices এবং দুই subtotal preview trace করুন। `Q08/Q16/Q17/Q18/Q27` থেকে প্রয়োজনীয় সিদ্ধান্তগুলো আলাদা করুন। হিসাবরক্ষক/মালিকের একটি worked bill-এ পণ্যমূল্য, discount, tax/AIT, rounding এবং supplier-কে প্রদেয় অঙ্ক মিলিয়ে লিখুন। সিদ্ধান্ত না আসা পর্যন্ত posting বন্ধ থাকবে।
2. **Supplier Payment → Accounts Payable → General Ledger।** এক supplier/এক bill/এক cash বা bank account-এ partial ও full payment-এর প্রস্তাব মালিকের সঙ্গে নিশ্চিত করুন। ১,০০০ টাকা opening payable ও ২৫০ টাকা payment-এর নমুনায় bill outstanding ও supplier/control balance ৭৫০ হবে। Cash/bank কমবে ২৫০। একই request retry-তে দ্বিগুণ payment হবে না। আগে draft, পরে আলাদা অনুমোদনে posting/reversal ও audit।
3. **বাস্তব ledger ও রিপোর্ট।** Existing journal/COA reuse করে opening balances, period lock, posting permissions, balanced journals, correction/reversal এবং source-document links। Posted entries থেকে supplier/customer subledger, Trial Balance, P&L, Balance Sheet, cash flow, aging ও reconciliation যাচাই করুন।
4. **Inventory, Sales ও বাকি কার্যক্রম।** Stock costing, transfers, damages, returns, Q35 delivery eligibility, invoicing, customer receipts, VAT reports, budgets, comparative reports ও exports। দেখানো screenshots-এ barcode, reorder, salesman analysis ও batch production (formula, raw material issue, finished goods, cost/variance) চাওয়া হয়েছে। এগুলোর detail ও release priority যাচাই করুন।
5. **Go-live।** আলাদা অনুমোদিত test environment-এ authentication/access, migrations, integration, concurrent requests, reconciliation, backup/restore ও user acceptance। তারপর আলাদা deployment approval।

প্রতি কাজ শেষে ফাইল, আচরণের পরিবর্তন, কোন নমুনা পরীক্ষা হয়েছে, ফল ও বাকি সীমা লিখুন। একই পুরোনো প্রশ্ন বারবার করার আগে decision record দেখুন। কোনো সিদ্ধান্তে আটকে গেলে অন্য অনুমোদিত source কাজ এগিয়ে নিন।

## নতুন চ্যাটে পাঠানোর প্রথম মেসেজ

> তুমি বিদ্যমান Shade ERP প্রজেক্টে কাজ করবে। প্রথমে এই হ্যান্ডঅফ, AGENTS.md ও চারটি master planning document পড়ো। বর্তমান source থেকে Supplier Bill → Payable → Supplier Payment → Journal পর্যন্ত পথ অনুসরণ করো। প্রথম উত্তরে ফাইল/মেথডসহ জানাও কোথায় কার্যকর source আছে, কোন অংশ শুধু browser preview, কোথায় প্রথম বাস্তব ঘাটতি এবং সেটি পূরণে আমার কোন business decision প্রয়োজন। Rounding-এর দুই বিকল্পের জন্য একই synthetic bill-এর অঙ্ক দেখাও। প্রথম কাজটি read-only source review। কোনো command দিয়ে app/test/build/database চালাবে না, credential পড়বে না, route সক্রিয় করবে না। তারপর অনুমোদিত ছোট পরিবর্তন দিয়ে এগোও। আমার লক্ষ্য পুনরায় নতুন dashboard বানানো নয়, একটি বিল থেকে payment, supplier statement ও General Ledger পর্যন্ত হিসাব মেলানো।
