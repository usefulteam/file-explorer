import { createSignal, onSettled } from "solid-js";

const MOBILE_QUERY = "(max-width: 767.98px)";

/** `true` below Tailwind's `md` breakpoint. */
export function createIsMobile() {
	const [isMobile, setIsMobile] = createSignal(false);

	onSettled(() => {
		const query = window.matchMedia(MOBILE_QUERY);
		const update = () => setIsMobile(query.matches);
		update();
		query.addEventListener("change", update);
		return () => query.removeEventListener("change", update);
	});

	return isMobile;
}
