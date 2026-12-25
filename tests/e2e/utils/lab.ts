import { testsCli } from './debug-log';

// The webhook lab (tests/lab/webhook-lab.php, SPEC §12): a fake receiver for `.lab.test` hosts.
const LOG = 'wp-content/perfwhlog-lab.jsonl';

/** `on` copies the lab into the tests site's mu-plugins; `off` removes it and its log. */
export function webhookLab( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-webhook-log/tests/lab/webhook-lab.php wp-content/mu-plugins/perfwhlog-lab.php && rm -f ${ LOG }`
			: `rm -f wp-content/mu-plugins/perfwhlog-lab.php ${ LOG }`
	);
}

export type LabRequest = { url: string; method: string; headers: Record< string, string >; body: string };

/** The requests the lab has answered so far, then emptied. */
export function labRequests(): LabRequest[] {
	const lines = testsCli( `cat ${ LOG } 2>/dev/null || true; rm -f ${ LOG }` );
	return lines.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as LabRequest );
}
