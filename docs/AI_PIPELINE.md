# AI Pipeline: What It Does and Does Not Do

Intake uses a language model to suggest what an item is and to draft its listing. A person decides. This page covers the limits; the mechanics are in [PRODUCT_RESEARCH_ORCHESTRATOR.md](PRODUCT_RESEARCH_ORCHESTRATOR.md).

## What grounds the model

- Before identification, the item's own identifiers are searched on eBay (Browse API). The titles found go into the prompt as evidence. If eBay finds nothing, the prompt says nothing about listings.
- `PromptService::GROUNDING_RULES` is appended in code to every identification prompt: identify only from the evidence, and answer "not identified" rather than guess. Editing a prompt in admin cannot remove it.
- The Gemini calls have no search tool. Prices, listings, images and links in their answers are dropped (`ModelOutput::withoutSources()`); those fields are filled from eBay results, or by a person through the browser extension.
- Without eBay listings there is no research call. The item gets a manual-research template.

## What is validated

- Identification and research answers must match a schema (`ResponseSchema`). `ModelOutput::decode()` checks again on our side: a missing required field, a wrong type, an unknown confidence value or cut-off JSON means the answer is thrown away.
- Marketplace images are attached only above a title-relevance floor (`GeminiProductResearch::MIN_IMAGE_RELEVANCE`).
- This checks form, not truth. A well-formed wrong answer passes, which is why the review step exists.

## When a person reviews

`ProcessQueueItem::determineProcessingStatus()` sends an item to `needs_review` when any of these is true:

- the model's own confidence is low, none or missing
- there was no research, or manual research is needed
- no relevant image was found
- the quality score is under 60

Filled-in fields cannot lift an item out of review. `ready_for_listing` also needs high confidence, 3 of 4 key fields and a quality score of at least 80. That status does not publish anything: a person still does that.

When someone publishes, completes or sends back an item, `IntakeReviewRecorder` stores who did it, when, and each field they changed.

## How it is measured

```bash
php artisan intake:evaluate                       # stored answers, no network, runs in CI
php artisan intake:evaluate --save=before.json
php artisan intake:evaluate --compare=before.json
php artisan intake:evaluate --live                # asks Gemini, costs money, needs GEMINI_EVAL_API_KEY
```

It reports correct manufacturer, part number and product, items not identified, and answers that were confident and wrong.

**There is no accuracy figure yet.** The set has four items, their labels are not confirmed, and the stored answers were written by hand to test the scorer. Real numbers need a live run on more items with checked labels.

## What is not built

- **Sold prices from eBay.** Suggested prices are the median of active asking prices. Sold prices a person captures with the browser extension are shown to the reviewer and are not given to the model.
- **Learning from corrections.** They are stored. Nothing reads them back into prompts or scores.
- **Calibrated confidence.** The level is what the model says about itself.
- **Fact-checking.** Specifications, descriptions and a UPC suggested by the model are not checked against another source.
- **Stage 2 prompts in admin.** They can be edited there, but the pipeline does not use them.
