# Changelog

## 1.1.1

### Fixed

- A category or a value of an attribute that creates something in the shop, or that the AI is not sure of, is always asked, whatever the number of questions, and never written before the answer: past the 20 questions of a series, it was applied with its proposed answer, and products were filed in unrelated categories. The columns and rules keep the 20 places, then the categories and values of the shop the AI is sure of. An import of the supplier is refused while the question of a category or a value is open, and the deposit page says how many wait, with a link to each series. A series can therefore hold hundreds of questions: it lists the columns and rules first (a purchase price at the head), then the values without an answer, what creates something, what is not sure and the rest; finishing it with the box that takes the proposed answers accepts them at once, the box says how many categories or values are not sure or would be created, and the sheets of those are marked to review, a sure creation included. A category or a value the assistant proposes to create is no longer created without a question; the list of what an earlier analysis created that way stays on its pages.
- "Accept everything above the threshold" writes all its answers together, or none, and no longer times out on a long series. A question that one of these answers leaves with nothing to ask is left open instead of stopping the block.
- The question of a product reference with a proposed category is no longer asked once a column is read as the category.
- The categories and values proposed for a column are no longer asked once the merchant ignores that column, and no longer hold back the import. They come back if the column is read again.
- The AI is told to propose a new category rather than force an unrelated one, and what a high certainty on a category of the shop or on a new one means.
- The deposit page no longer says that the analysis has questions once none waits.

## 1.1.0

Run `php Thelia module:refresh` after the update: it applies `Config/update/1.1.0.sql`, which adds two tables (see the README for what to do after it).

### Fixed

- A new family, attribute value or product that the AI answers wrongly twice no longer fails the whole analysis, nor loses the other answers it paid for. It becomes a question that proposes nothing and that only the merchant can answer: it is never accepted with the others, the series cannot be finished without it, and an import of the supplier is refused while it waits, whichever series holds it. It takes none of the 20 places of the questions of a series. It is asked to the AI again, and billed again, only when the merchant starts another analysis, and the deposit page says so.
- The AI that answers nothing usable is no longer paid for every value: after two requests in a row without one right answer, the analysis stops. With no right answer at all, it fails and can be started again. Otherwise the right answers are kept and the other values are left for another analysis; the import of files that hold them is refused until then, by the worker, with its message on the deposit page. The merchant can also answer for them himself from the deposit page, without any AI call. One analysis sends 80 matching requests at most, each asked twice at most.
- An answer cut at the output limit no longer stops the analysis as a safety refusal: the request is halved, twice at most. An answer out of the expected shape is asked again like any refused answer.
- What the merchant answers, or a series he finishes, while the AI answers is no longer overwritten, and new questions never go into a finished series.
- When the merchant corrects a column the AI read as a category or an attribute, the categories or values already settled for it are no longer written in the other field, whatever the order of the answers.
- What the merchant answers while a feature proposal is being applied to the same supplier is no longer overwritten.
- A value left without a match, or asked without any answer of the AI, no longer waits once its column is read another way: no question, no count, no refused import, and no category path written in a feature. It waits again if the column is read back.
- The questions made by "answer them yourself" lead back to their deposit when its analysis had asked none, so that finishing the series returns to it.
- An unknown supplier analysed again still says how many values were left without a match.
- The deposit page says how many values or products are beyond the limits of one analysis, and what the import does with them.
- The series page announces 20 upcoming questions at most, and holds one list of suggestions for the categories and one per attribute.
- The cost of an answer paid for, then blocked by a safety check, is counted.
- The free answer of a question suggests the categories of the shop, or the values of the attribute, and says that an unknown path creates a category.
- A reason longer than 500 characters is cut instead of refusing the answer.
- Each refused answer of the AI is written to the log of the shop, with its usage, the try, the AI usage log row and why it was refused, without the answer nor data of the supplier.

### Added

- A monthly AI spending ceiling for the module, all its usages together, set on the home page of the assistant: 2 US dollars by default, empty or 0 for none. The page shows what was spent this month. **A shop that updates gets the default ceiling.**
- A box on the deposit page, unticked by default, takes offline the products of the supplier the files no longer hold, with their number before the import. A screen per supplier model lists these withdrawn products, puts them online again or deletes them. Nothing deletes a product unless a person asks for it. Only products that an import of the supplier model created are concerned: products made by hand or by another supplier are never touched, and sheets recorded before their origin was kept are never taken offline. The import is refused, to be simulated again, when another import of the supplier was asked since the simulation, or when more products are absent than the page showed. The number shown stays a maximum while the import is followed: when more products are absent by then, none is taken offline and the page says so. What follows an import is not run more than 24 hours after its end. The page also says how many lines of the files have no reference. Nothing is taken offline, and nothing is brought back, once a later import of the supplier was asked. When what follows an import fails, the deposit page says so and offers to relaunch it; without the box, the relaunch takes nothing offline. A withdrawn product that comes back in a file stays offline and goes back to review.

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
