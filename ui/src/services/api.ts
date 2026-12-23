import { config } from "./config";
import { __ } from "./i18n";

/** A failed REST request. `message` comes from the server and is safe to show. */
export class ApiError extends Error {
	constructor(
		message: string,
		readonly status: number,
	) {
		super(message);
	}
}

interface RequestOptions {
	method?: "GET" | "POST" | "PUT" | "PATCH" | "DELETE";
	query?: Record<string, string | number | boolean>;
	/** Sent as JSON, or as multipart when it is a FormData. */
	body?: Record<string, unknown> | FormData;
	headers?: Record<string, string>;
}

let nonce = config.nonce;

/** Full URL of a plugin route, e.g. `/files`. */
function restUrl(route: string, query: RequestOptions["query"] = {}): string {
	const params = new URLSearchParams();
	for (const [key, value] of Object.entries(query))
		params.set(key, String(value));
	const search = params.toString();
	// Without pretty permalinks the root is `/index.php?rest_route=/file-explorer/v1`.
	const separator = config.restUrl.includes("?") ? "&" : "?";
	return config.restUrl + route + (search && separator + search);
}

/** URL for elements that can't send headers (<img>, <video>, links): the nonce goes along. */
export const authenticatedUrl = (
	route: string,
	query: RequestOptions["query"],
) => restUrl(route, { ...query, _wpnonce: nonce });

async function refreshNonce(): Promise<void> {
	const response = await fetch(config.nonceUrl);
	const text = response.ok ? (await response.text()).trim() : "";
	if (!/^[a-z0-9]{6,}$/i.test(text))
		throw new ApiError(
			__("Your session has expired. Reload the page to sign in again."),
			401,
		);
	nonce = text;
}

async function send(route: string, options: RequestOptions): Promise<Response> {
	const { method = "GET", query, body, headers } = options;
	const isForm = body instanceof FormData;
	// Some servers only let GET and POST through; WordPress reads the real method from the header.
	const override = method !== "GET" && method !== "POST";
	return fetch(restUrl(route, query), {
		method: override ? "POST" : method,
		headers: {
			"X-WP-Nonce": nonce,
			...(override && { "X-HTTP-Method-Override": method }),
			...(body && !isForm && { "Content-Type": "application/json" }),
			...headers,
		},
		body: isForm ? body : body && JSON.stringify(body),
	});
}

/** Send a request and return the raw response. Throws an ApiError unless it succeeded. */
export async function request(
	route: string,
	options: RequestOptions = {},
): Promise<Response> {
	let response = await send(route, options);
	for (let retried = false; !response.ok; retried = true) {
		const error = (await response.json().catch(() => null)) as {
			code?: string;
			message?: string;
		} | null;
		if (retried || error?.code !== "rest_cookie_invalid_nonce")
			throw new ApiError(
				error?.message ||
					__("The server could not answer (HTTP %d).", response.status),
				response.status,
			);
		await refreshNonce();
		response = await send(route, options);
	}
	return response;
}

/** Send a request and return its JSON body (the plugin's `{ success, message, data }` envelope). */
export async function requestJson<T>(
	route: string,
	options?: RequestOptions,
): Promise<T> {
	const response = await request(route, options);
	try {
		return (await response.json()) as T;
	} catch {
		// E.g. a PHP warning printed before the JSON.
		throw new ApiError(
			__("The server sent an invalid response."),
			response.status,
		);
	}
}
