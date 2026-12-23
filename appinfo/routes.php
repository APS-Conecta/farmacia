<?php

declare(strict_types=1);

// The route table grows by slice: import/export (S7+) adds the controllers
// that own them. The OCS surface (S11) does NOT live here — it registers by
// attribute on its own controller, and its public URL is Spanish
// (/api/v1/medicamentos) where these internal ones are English, the
// language split applied to identifiers («abastece» excepted: it is the
// domain's own word, CONTEXT.md's, and there is no English name for a
// thing each CESFAM defines for itself).
return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

		// Every route here but page#index is for editors only, and so are the
		// OCS writes: Access\EditorsOnly, ADR-0006.
		['name' => 'medication#create', 'url' => '/medications', 'verb' => 'POST'],
		['name' => 'medication#update', 'url' => '/medications/{id}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		// The page reads both lists again after an apply or an undo.
		['name' => 'medication#index', 'url' => '/medications', 'verb' => 'GET'],
		// Retires rather than destroys. /medications/retired cannot be confused
		// with /medications/{id} because no GET route takes an {id} — the
		// structural invariant territorio documents at its own table.
		['name' => 'medication#retired', 'url' => '/medications/retired', 'verb' => 'GET'],
		['name' => 'medication#destroy', 'url' => '/medications/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],
		['name' => 'medication#restore', 'url' => '/medications/{id}/restore', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'medication#markUnavailable', 'url' => '/medications/{id}/unavailable', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'medication#markAvailable', 'url' => '/medications/{id}/unavailable', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],

		// The vocabulary is the clinic's own data the moment the seed lands
		// (EnsureSeedData's words), and removing a word in use is refused.
		// Addressed by slug because the
		// slug survives a rename; no `?force` anywhere, because removal is
		// refused while anything still references the word (territorio#ADR-0016's
		// shape) and there is nothing for a caller to choose.
		['name' => 'category#create', 'url' => '/categories', 'verb' => 'POST'],
		['name' => 'category#update', 'url' => '/categories/{slug}', 'verb' => 'PUT'],
		['name' => 'category#destroy', 'url' => '/categories/{slug}', 'verb' => 'DELETE'],
		['name' => 'abastece#create', 'url' => '/abastece', 'verb' => 'POST'],
		['name' => 'abastece#update', 'url' => '/abastece/{slug}', 'verb' => 'PUT'],
		['name' => 'abastece#destroy', 'url' => '/abastece/{slug}', 'verb' => 'DELETE'],
		// Niveles de lactancia have no slug: they are addressed by id.
		['name' => 'level#create', 'url' => '/levels', 'verb' => 'POST'],
		['name' => 'level#update', 'url' => '/levels/{id}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],
		['name' => 'level#destroy', 'url' => '/levels/{id}', 'verb' => 'DELETE',
			'requirements' => ['id' => '\d+']],

		// Nothing lands in the medication tables until the batch is applied
		// from its review. The occ command runs through the same service, so
		// the two doors cannot drift.
		//
		// batches is declared before review on purpose: 'batches' would bind
		// to {id} and the review would answer for a batch called «batches».
		// The medication block above avoids the collision structurally (no
		// GET takes an {id}); this block cannot, because reopening a staged
		// batch after a page reload IS a GET by id.
		['name' => 'import#upload', 'url' => '/import', 'verb' => 'POST'],
		['name' => 'import#batches', 'url' => '/import/batches', 'verb' => 'GET'],
		['name' => 'import#review', 'url' => '/import/{id}', 'verb' => 'GET',
			'requirements' => ['id' => '\d+']],
		['name' => 'import#correct', 'url' => '/import/rows/{id}', 'verb' => 'PUT',
			'requirements' => ['id' => '\d+']],

		// Landing and unlanding a review: apply walks the rows the person
		// approved, discard closes the batch without landing anything, and
		// revert takes an applied batch back out (territorio's import#revert
		// shape). POST, all three: each one moves the batch's state.
		['name' => 'import#apply', 'url' => '/import/{id}/apply', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'import#discard', 'url' => '/import/{id}/discard', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],
		['name' => 'import#revert', 'url' => '/import/{id}/revert', 'verb' => 'POST',
			'requirements' => ['id' => '\d+']],

		// The export is the import's mirror: the same grammar, the other
		// direction. The export takes no filter (`?format=` only picks Excel or CSV) — the whole live list is
		// the export (a filtered copy would quietly stop being the
		// vademécum), so there is no set for a caller to choose, and GET
		// makes the download a plain link the browser navigates to.
		['name' => 'export#plain', 'url' => '/export', 'verb' => 'GET'],
		// The empty Planilla the import page offers: a plain link, like the export.
		['name' => 'export#template', 'url' => '/export/template', 'verb' => 'GET'],
	],
];
