<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of ActivityPub for BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 * https://github.com/ddbase3/ActivityPub
 **********************************************************************/


namespace Base3\ActivityPub\Output;

use Base3\ActivityPub\Service\ActivityPubDocuments;
use Base3\ActivityPub\Service\ActivityPubMaintenanceActions;
use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IRequest;

final class ActivityPubMaintenance implements IOutput {

	public function __construct(
		private readonly IRequest $request,
		private readonly ActivityPubMaintenanceActions $actions
	) {}

	public static function getName(): string { return 'activitypubmaintenance'; }

	public function getOutput(string $out = 'html', bool $final = false): string {
		if (PHP_SAPI !== 'cli' || !$this->request->isCli()) {
			http_response_code(403);
			return '{"error":"cli_only"}';
		}
		$action = $this->request->get('action', 'status');
		$selection = $this->request->get('ids');
		if (is_string($selection)) $selection = explode(',', $selection);
		$result = $this->actions->execute(is_string($action) ? $action : '', [
			'account'=>$this->request->get('account'),
			'id'=>$this->request->get('id'),
			'ids'=>$selection,
			'content_id'=>$this->request->get('content_id'),
			'offset'=>$this->request->get('offset', '0')
		]);
		return ActivityPubDocuments::json($result) . "\n";
	}
}
