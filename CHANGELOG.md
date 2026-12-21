# Changelog

## 1.0.0

First release, alpha. Requires Thelia 3.3.0 or later and CsvImporter 2.1.0 or later.

- Supplier models: a deposit of supplier files is recognised by its headers and names, merged into one working table (wide or long layout, several files) and imported by CsvImporter, as a simulation or for real.
- Analysis of an unknown file by the AI layer of Thelia: it proposes the supplier model (columns, categories, attributes, rules) and asks the merchant, one question at a time, what it is not sure of. A purchase price is never imported as a selling price without the merchant's answer.
- Writing of the product texts and their translation into the ticked languages, as a background job, with a cost estimate, pause and resume. Texts edited by hand are never overwritten.
- Feature referential: useful features chosen from the files, matched with those of the shop, names and values translated.
- Back-office screens, from the deposit of the files to putting the sheets online, the `admin.catalogassistant.publish` permission, the purge of deposits, and the `ProductSheetWrittenEvent` and `SheetsPublishedEvent` events for a project module.
