import { Search, X } from "@lucide/solid";
import { createSignal, Show } from "solid-js";
import { focusOnMount } from "~/utils/dom";
import { __ } from "~/services/i18n";

interface SearchBarProps {
	query: string;
	onSearch: (query: string) => void;
}

export default function SearchBar(props: SearchBarProps) {
	const [isMobileSearchOpen, setIsMobileSearchOpen] = createSignal(false);

	const handleClear = () => {
		props.onSearch("");
		setIsMobileSearchOpen(false);
	};

	return (
		<div data-component="SearchBar" class="flex items-center">
			{/* Mobile search overlay */}
			<Show when={isMobileSearchOpen()}>
				<div class="absolute inset-0 z-30 flex animate-in items-center bg-main px-3 duration-150 fade-in">
					<Search class="mr-2 h-4 w-4 shrink-0 text-secondary" />
					<input
						ref={focusOnMount(false)}
						type="text"
						value={props.query}
						onInput={(e) => props.onSearch(e.currentTarget.value)}
						placeholder={__("Search current folder...")}
						aria-label={__("Search current folder...")}
						class="h-full flex-1 bg-transparent text-xs text-primary outline-none sm:text-sm"
					/>
					<button
						type="button"
						onClick={handleClear}
						class="rounded-full p-1.5 text-secondary hover:bg-item-hover"
						title={__("Close search")}
					>
						<X class="h-4 w-4" />
					</button>
				</div>
			</Show>

			{/* Mobile trigger */}
			<button
				type="button"
				class="flex min-h-9 min-w-9 items-center justify-center rounded-full p-2 text-secondary hover:bg-item-hover md:hidden"
				onClick={() => setIsMobileSearchOpen(true)}
				title={__("Search")}
			>
				<Search class="h-4 w-4" />
			</button>

			{/* Desktop bar */}
			<div class="hidden h-8 w-56 items-center rounded-md border border-transparent bg-address px-3 py-1 transition-all duration-200 focus-within:border-accent focus-within:bg-main hover:border-base-border md:flex lg:w-64">
				<Search class="mr-2 h-3.5 w-3.5 shrink-0 text-secondary" />
				<input
					type="text"
					placeholder={__("Search folder")}
					aria-label={__("Search folder")}
					value={props.query}
					onInput={(e) => props.onSearch(e.currentTarget.value)}
					class="w-full border-none bg-transparent text-xs text-primary outline-none placeholder:text-secondary"
				/>
				<Show when={props.query}>
					<button
						type="button"
						onClick={() => props.onSearch("")}
						class="ml-1 text-secondary hover:text-primary"
						title={__("Clear search")}
					>
						<X class="h-3.5 w-3.5" />
					</button>
				</Show>
			</div>
		</div>
	);
}
