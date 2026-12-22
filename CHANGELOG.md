# Changelog

## 1.0.1

Run `php Thelia module:refresh` after the update: it applies `Config/update/1.0.1.sql`.

### Fixed

- The form of a new deposit no longer selects the first known supplier: a file sent with only the name of a new supplier went to that other supplier.
- A sheet written after a writing that failed no longer shows the reason of the failure, nor stays to review for it.
- Activating the module creates its tables when it has none. Before, a shop that added the module after its installation got an error page until `module:schema:apply` was run.
- An import no longer overwrites a text, a brand, a category, a feature or a template already filled in the shop that the module never wrote: the value of the shop is kept, with a warning on the line of the report. On an existing catalog, the first import of a supplier keeps the titles and categories that differ from the file. An empty field is filled as before.
- A deposit of more than 8 files of an unknown supplier can be analysed: the files of the same nature are described to the AI by one sample per group, 8 groups at most. When the files cannot be brought down to 8 groups, the deposit is refused with a clear message.
- The files of a deposit are merged by the queue worker, no longer by the web request: the deposit page follows the preparation of a simulation or of an import and says why it failed. Without a queue, the merge still runs in the request.
- The columns that grow with the number of files, columns or values of a deposit are `MEDIUMTEXT`: a large deposit no longer overflows them. The mapping of a profile, which CsvImporter stores, needs CsvImporter 2.1.1 to go over 64 KB.
- The settings of a supplier model cannot be changed, nor the model deleted, while one of its deposits is being prepared.
- The job of a simulation or of an import is recorded on the deposit before it starts: a worker that is killed cannot lead to a second import.
- A database error met while an import is prepared goes to the log, no longer to the screen.

### Added

- After a simulation, the deposit page lists what the import will create in the shop. Before it, the pages of the deposit and of the questions list the categories and the attribute values that go in without a question, when an analysis has more than 20 questions.
- A simulation or an import that no worker took yet can be cancelled.
- The deposit page names the files that match no file of the supplier model, which the merge leaves out.

## 1.0.0

First release, alpha. Requires Thelia 3.3.0 or later and CsvImporter 2.1.0 or later.

- Supplier models: a deposit of supplier files is recognised by its headers and names, merged into one working table (wide or long layout, several files) and imported by CsvImporter, as a simulation or for real.
- Analysis of an unknown file by the AI layer of Thelia: it proposes the supplier model (columns, categories, attributes, rules) and asks the merchant, one question at a time, what it is not sure of. A purchase price is never imported as a selling price without the merchant's answer.
- Writing of the product texts and their translation into the ticked languages, as a background job, with a cost estimate, pause and resume. Texts edited by hand are never overwritten.
- Feature referential: useful features chosen from the files, matched with those of the shop, names and values translated.
- Back-office screens, from the deposit of the files to putting the sheets online, the `admin.catalogassistant.publish` permission, the purge of deposits, and the `ProductSheetWrittenEvent` and `SheetsPublishedEvent` events for a project module.
