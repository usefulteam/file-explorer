import {
	Code,
	FileText,
	Image as ImageIcon,
	Save,
	SquarePen,
	X,
} from "@lucide/solid";
import {
	createMemo,
	createSignal,
	lazy,
	Loading,
	Match,
	Show,
	Switch,
} from "solid-js";
import { createEscapeKey } from "~/primitives/create-escape-key";
import { fileService } from "~/services/file-service";
import { FileType, type FileSystemItem } from "~/types/explorer";
import { typeLabel } from "~/utils/file-type";
import { formatDate } from "~/utils/format";
import type { CodeEditorHandle } from "../editor/CodeEditor";
import FileName from "../explorer/FileName";
import { __ } from "~/services/i18n";

// CodeMirror is only needed once someone clicks Edit.
const CodeEditor = lazy(() => import("../editor/CodeEditor"));

interface FilePreviewModalProps {
	item: FileSystemItem | null;
	onClose: (refresh?: boolean) => void;
	onDownload: (item: FileSystemItem) => void;
}

const SECONDARY_BUTTON =
	"bg-item-hover hover:bg-base-border text-primary min-h-[36px] rounded-md px-3.5 py-2 font-medium transition-colors";
const PRIMARY_BUTTON =
	"bg-accent hover:bg-accent-hover text-accent-text min-h-[36px] rounded-md px-3.5 py-2 font-medium shadow-xs transition-colors";

interface TextResult {
	content: string | null;
	editable?: boolean;
	error?: string;
}

function FilePreviewModalContent(props: {
	item: FileSystemItem;
	onClose: (refresh?: boolean) => void;
	onDownload: (item: FileSystemItem) => void;
}) {
	// `props.item` is fixed for this instance: the parent re-creates it per item (keyed <Show>).
	const [isEditing, setIsEditing] = createSignal(false);
	const [isSaving, setIsSaving] = createSignal(false);
	const [saveError, setSaveError] = createSignal<string | null>(null);

	const mediaUrl = fileService.mediaUrl(props.item.id);
	const isMedia = [FileType.IMAGE, FileType.VIDEO, FileType.AUDIO].includes(
		props.item.type,
	);

	// Anything that isn't media is tried as text; the server says if it's binary or too large.
	// `undefined` while loading: the header reads this too, so it can't sit in a <Loading> boundary.
	const text = createMemo<TextResult | undefined>(
		() =>
			isMedia
				? { content: null }
				: fileService.readTextFile(props.item.id).then(
						({ content, editable }) => ({ content, editable }),
						(error: Error) => ({ content: null, error: error.message }),
					),
		{ loadingValue: undefined },
	);
	const textContent = () => text()?.content ?? null;
	const isText = () => textContent() !== null;

	let editor: CodeEditorHandle | undefined;

	const startEditing = () => setIsEditing(true);

	const handleSave = async () => {
		if (!editor || isSaving()) return;
		setIsSaving(true);
		setSaveError(null);
		try {
			await fileService.writeTextFile(props.item.id, editor.getValue());
			setIsEditing(false);
			props.onClose(true);
		} catch (error) {
			setSaveError(
				error instanceof Error ? error.message : __("Something went wrong"),
			);
		} finally {
			setIsSaving(false);
		}
	};

	// While editing, Escape belongs to the editor (and must not discard changes).
	createEscapeKey(() => {
		if (!isEditing()) props.onClose();
	});

	const handleDownload = () => props.onDownload(props.item);

	return (
		<div
			data-component="FilePreviewModalContent"
			// The editor scrolls internally (and only renders visible lines), so give it a fixed height.
			class={`flex w-full max-w-4xl animate-in flex-col overflow-hidden rounded-xl border border-base-border bg-main shadow-2xl duration-200 fade-in zoom-in-95 ${isEditing() ? "h-[92vh]" : "max-h-[92vh]"}`}
			role="dialog"
			aria-modal="true"
			aria-label={props.item.name}
		>
			{/* Header */}
			<div class="flex items-center justify-between border-b border-base-border bg-sidebar px-3 py-2.5 sm:px-4 sm:py-3">
				<div class="flex min-w-0 flex-1 items-center gap-2 overflow-hidden">
					<Switch fallback={<FileText class="h-5 w-5 shrink-0 text-accent" />}>
						<Match when={props.item.type === FileType.IMAGE}>
							<ImageIcon class="h-5 w-5 shrink-0 text-purple-600" />
						</Match>
						<Match when={props.item.type === FileType.CODE}>
							<Code class="h-5 w-5 shrink-0 text-green-600" />
						</Match>
					</Switch>
					<FileName
						name={props.item.name}
						class="text-sm font-semibold text-primary sm:text-base"
					/>
					<Show when={isEditing()}>
						<span class="ml-1 shrink-0 rounded-sm bg-badge-warn-bg px-2 py-0.5 text-xs font-semibold text-badge-warn-text">
							{__("Editing")}
						</span>
					</Show>
					<Show when={saveError()}>
						<span class="ml-2 shrink-0 text-xs font-medium text-red-500">
							{saveError()}
						</span>
					</Show>
				</div>
				<div class="ml-2 flex shrink-0 items-center gap-1.5 sm:gap-2">
					<Show when={text()?.editable && !isEditing()}>
						<button
							type="button"
							onClick={startEditing}
							class="flex min-h-9 items-center gap-1 rounded-md border border-base-border bg-main px-2.5 py-1 text-xs font-semibold text-primary transition-colors hover:bg-item-hover sm:px-3"
						>
							<SquarePen class="h-3.5 w-3.5" /> {__("Edit")}
						</button>
					</Show>
					<button
						type="button"
						onClick={() => props.onClose()}
						class="flex min-h-9 min-w-9 items-center justify-center rounded-full p-1 text-secondary transition-colors hover:bg-item-hover hover:text-primary"
						title={__("Close")}
					>
						<X class="h-5 w-5" />
					</button>
				</div>
			</div>

			{/* Content */}
			<div class="relative flex min-h-75 flex-1 items-stretch justify-center overflow-auto bg-app p-0 sm:min-h-100">
				<Switch
					fallback={
						<div class="flex w-full flex-col items-center justify-center gap-3 p-8 text-center text-secondary">
							<p class="max-w-sm text-sm">{text()?.error}</p>
							<span class="rounded-md bg-item-hover px-2.5 py-1 text-xs uppercase">
								{typeLabel(props.item.type)}
							</span>
							<button
								type="button"
								onClick={handleDownload}
								class="mt-2 rounded-lg bg-accent px-4 py-2 text-xs font-medium text-accent-text shadow-xs transition-all hover:bg-accent-hover"
							>
								{__("Download")}
							</button>
						</div>
					}
				>
					<Match when={props.item.type === FileType.IMAGE}>
						<div class="flex w-full flex-col items-center justify-center p-6 text-center">
							<img
								src={mediaUrl}
								alt={props.item.name}
								class="max-h-[70vh] max-w-full rounded-md object-contain shadow-md"
							/>
						</div>
					</Match>
					<Match when={props.item.type === FileType.VIDEO}>
						<div class="flex w-full items-center justify-center bg-black p-2">
							<video src={mediaUrl} controls class="max-h-[70vh] max-w-full" />
						</div>
					</Match>
					<Match when={props.item.type === FileType.AUDIO}>
						<div class="flex w-full items-center justify-center p-6">
							<audio src={mediaUrl} controls class="w-full max-w-md" />
						</div>
					</Match>
					<Match when={text() === undefined}>
						<div class="flex w-full items-center justify-center">
							<div class="h-8 w-8 animate-spin rounded-full border-[3px] border-accent/20 border-t-accent" />
						</div>
					</Match>
					<Match when={isText()}>
						<div class="flex w-full flex-col">
							<Show
								when={isEditing()}
								fallback={
									<div class="w-full overflow-auto bg-main p-4 font-mono text-xs whitespace-pre-wrap text-primary select-text sm:p-6 sm:text-sm">
										{textContent() || __("This file is empty.")}
									</div>
								}
							>
								<Loading
									fallback={
										<div class="flex flex-1 items-center justify-center">
											<div class="h-8 w-8 animate-spin rounded-full border-[3px] border-accent/20 border-t-accent" />
										</div>
									}
								>
									<CodeEditor
										ref={(handle) => (editor = handle)}
										initialValue={textContent() ?? ""}
										filename={props.item.name}
										onSave={handleSave}
										class="min-h-0 flex-1 overflow-hidden text-xs sm:text-sm"
									/>
								</Loading>
							</Show>
						</div>
					</Match>
				</Switch>
			</div>

			{/* Footer */}
			<div class="flex items-center justify-between border-t border-base-border bg-main p-2.5 text-xs sm:p-3">
				<div class="mr-2 truncate font-mono text-secondary tabular-nums">
					{__("Modified: %s", formatDate(props.item.updatedAt))}
				</div>
				<div class="flex shrink-0 gap-2">
					<Show
						when={isEditing()}
						fallback={
							<>
								<button
									type="button"
									onClick={() => props.onClose()}
									class={SECONDARY_BUTTON}
								>
									{__("Close")}
								</button>
								<button
									type="button"
									class={PRIMARY_BUTTON}
									onClick={handleDownload}
								>
									{__("Download")}
								</button>
							</>
						}
					>
						<button
							type="button"
							onClick={() => setIsEditing(false)}
							class={SECONDARY_BUTTON}
						>
							{__("Cancel")}
						</button>
						<button
							type="button"
							onClick={handleSave}
							disabled={isSaving()}
							class={`${PRIMARY_BUTTON} flex items-center gap-1.5 disabled:opacity-50`}
						>
							<Show when={!isSaving()} fallback={__("Saving...")}>
								<Save class="h-3.5 w-3.5" /> {__("Save Changes")}
							</Show>
						</button>
					</Show>
				</div>
			</div>
		</div>
	);
}

export default function FilePreviewModal(props: FilePreviewModalProps) {
	return (
		<Show when={props.item} keyed>
			{(item) => (
				<div
					data-component="FilePreviewModal"
					class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-2 backdrop-blur-xs sm:p-4"
				>
					<FilePreviewModalContent
						item={item}
						onClose={props.onClose}
						onDownload={props.onDownload}
					/>
				</div>
			)}
		</Show>
	);
}
