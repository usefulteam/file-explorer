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
import { createFocusReturn } from "~/primitives/create-focus-return";
import { createLeaveWarning } from "~/primitives/create-leave-warning";
import { ApiError } from "~/services/api";
import { fileService } from "~/services/file-service";
import { notify } from "~/services/notify";
import { FileType, type FileSystemItem } from "~/types/explorer";
import { typeLabel } from "~/utils/file-type";
import { formatDate } from "~/utils/format";
import type { CodeEditorHandle } from "../editor/CodeEditor";
import type { ConfirmRequest } from "./ConfirmModal";
import FileName from "../explorer/FileName";
import { __ } from "~/services/i18n";

// CodeMirror is only needed once someone clicks Edit.
const CodeEditor = lazy(() => import("../editor/CodeEditor"));

interface FileDialogProps {
	/** A question is shown on top of this dialog. */
	isCovered: boolean;
	confirm: (request: ConfirmRequest) => void;
	onClose: () => void;
	onSaved: () => void;
	onDownload: (item: FileSystemItem) => void;
}

interface FilePreviewModalProps extends FileDialogProps {
	item: FileSystemItem | null;
}

const SECONDARY_BUTTON =
	"bg-item-hover hover:bg-base-border text-primary min-h-[36px] rounded-md px-3.5 py-2 font-medium transition-colors";
const PRIMARY_BUTTON =
	"bg-accent hover:bg-accent-hover text-accent-text min-h-[36px] rounded-md px-3.5 py-2 font-medium shadow-xs transition-colors";

interface TextResult {
	content: string | null;
	editable?: boolean;
	lastmodunix?: number | null;
	error?: string;
	/** Secret files can't be downloaded either. */
	isForbidden?: boolean;
}

function FilePreviewModalContent(
	props: FileDialogProps & { item: FileSystemItem },
) {
	let dialog: HTMLDivElement | undefined;
	// `props.item` is fixed for this instance: the parent re-creates it per item (keyed <Show>).
	const [isEditing, setIsEditing] = createSignal(false);
	const [isSaving, setIsSaving] = createSignal(false);
	const [saveError, setSaveError] = createSignal<string | null>(null);

	const [isMediaBroken, setIsMediaBroken] = createSignal(false);
	/** What was saved here, which is newer than what was loaded. */
	const [saved, setSaved] = createSignal<TextResult | null>(null);

	const mediaUrl = fileService.mediaUrl(props.item.id);
	const isMedia = [FileType.IMAGE, FileType.VIDEO, FileType.AUDIO].includes(
		props.item.type,
	);

	// Anything that isn't media is tried as text; the server says if it's binary or too large.
	// `undefined` while loading: the header reads this too, so it can't sit in a <Loading> boundary.
	const loaded = createMemo<TextResult | undefined>(
		() =>
			isMedia
				? { content: null }
				: fileService.readTextFile(props.item.id).then(
						(file) => file,
						(error: Error) => ({
							content: null,
							error: error.message,
							isForbidden: error instanceof ApiError && error.status === 403,
						}),
					),
		{ loadingValue: undefined },
	);
	const text = () => saved() ?? loaded();
	const textContent = () => text()?.content ?? null;
	const isText = () => textContent() !== null;

	let editor: CodeEditorHandle | undefined;

	const startEditing = () => {
		editor = undefined;
		setIsEditing(true);
	};
	const stopEditing = () => {
		setIsEditing(false);
		setSaveError(null);
	};

	const isDirty = () => isEditing() && !!editor?.isDirty();
	createLeaveWarning(isDirty);

	/** Run `action`, which ends editing, after asking if that would lose changes. */
	const leaveEditor = (action: () => void) => {
		if (!isDirty()) return action();
		props.confirm({
			title: __("Discard changes?"),
			message: __("Your changes to this file have not been saved."),
			confirmLabel: __("Discard"),
			action,
		});
	};
	const close = () => leaveEditor(() => props.onClose());

	/** Save and keep editing: what is typed meanwhile stays an unsaved change. */
	const save = async (overwrite = false) => {
		if (!editor || isSaving()) return;
		// The dialog may be closed before the answer arrives.
		const { item, confirm, onSaved } = props;
		const { content, markSaved } = editor.snapshot();
		setIsSaving(true);
		setSaveError(null);
		try {
			const lastmodunix = await fileService.writeTextFile(
				item.id,
				content,
				overwrite ? null : (text()?.lastmodunix ?? null),
			);
			markSaved();
			setSaved({ content, editable: true, lastmodunix });
			notify(__("File saved."));
			onSaved();
		} catch (error) {
			if (error instanceof ApiError && error.status === 409)
				confirm({
					title: __("The file has changed"),
					message: __(
						"Someone else changed this file after you opened it. Replace their version with yours?",
					),
					confirmLabel: __("Replace"),
					action: () => void save(true),
				});
			else
				setSaveError(
					error instanceof Error ? error.message : __("Something went wrong"),
				);
		} finally {
			setIsSaving(false);
		}
	};

	createFocusReturn(() => dialog);

	// While editing, Escape belongs to the editor (and must not discard changes).
	createEscapeKey(() => {
		if (!isEditing() && !props.isCovered) props.onClose();
	});

	const modifiedAt = () => {
		const time = text()?.lastmodunix;
		return time ? new Date(time * 1000).toISOString() : props.item.updatedAt;
	};

	const handleDownload = () => props.onDownload(props.item);

	return (
		<div
			data-component="FilePreviewModalContent"
			ref={dialog}
			tabindex={-1}
			// The editor scrolls internally (and only renders visible lines), so give it a fixed height.
			class={`flex w-full max-w-4xl animate-in flex-col overflow-hidden rounded-xl border border-base-border bg-main shadow-2xl duration-200 outline-none fade-in zoom-in-95 ${isEditing() ? "h-[92vh]" : "max-h-[92vh]"}`}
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
						onClick={close}
						class="flex min-h-9 min-w-9 items-center justify-center rounded-full p-1 text-secondary transition-colors hover:bg-item-hover hover:text-primary"
						title={__("Close")}
					>
						<X class="h-5 w-5" />
					</button>
				</div>
			</div>

			<Show when={saveError()}>
				<p
					role="alert"
					class="border-b border-base-border bg-red-500/10 px-4 py-2 text-xs font-medium wrap-anywhere text-red-500"
				>
					{saveError()}
				</p>
			</Show>

			{/* Content */}
			<div class="relative flex min-h-75 flex-1 items-stretch justify-center overflow-auto bg-app p-0 sm:min-h-100">
				<Switch
					fallback={
						<div class="flex w-full flex-col items-center justify-center gap-3 p-8 text-center text-secondary">
							<p class="max-w-sm text-sm">
								{isMedia
									? __("Your browser can't show this file.")
									: text()?.error}
							</p>
							<span class="rounded-md bg-item-hover px-2.5 py-1 text-xs uppercase">
								{typeLabel(props.item.type)}
							</span>
						</div>
					}
				>
					<Match when={props.item.type === FileType.IMAGE && !isMediaBroken()}>
						<div class="flex w-full flex-col items-center justify-center p-6 text-center">
							<img
								src={mediaUrl}
								alt={props.item.name}
								onError={() => setIsMediaBroken(true)}
								class="max-h-[70vh] max-w-full rounded-md object-contain shadow-md"
							/>
						</div>
					</Match>
					<Match when={props.item.type === FileType.VIDEO && !isMediaBroken()}>
						<div class="flex w-full items-center justify-center bg-black p-2">
							<video
								src={mediaUrl}
								controls
								onError={() => setIsMediaBroken(true)}
								class="max-h-[70vh] max-w-full"
							/>
						</div>
					</Match>
					<Match when={props.item.type === FileType.AUDIO && !isMediaBroken()}>
						<div class="flex w-full items-center justify-center p-6">
							<audio
								src={mediaUrl}
								controls
								onError={() => setIsMediaBroken(true)}
								class="w-full max-w-md"
							/>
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
										onSave={() => void save()}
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
					{__("Modified: %s", formatDate(modifiedAt()))}
				</div>
				<div class="flex shrink-0 gap-2">
					<Show
						when={isEditing()}
						fallback={
							<>
								<button type="button" onClick={close} class={SECONDARY_BUTTON}>
									{__("Close")}
								</button>
								<Show when={!text()?.isForbidden}>
									<button
										type="button"
										class={PRIMARY_BUTTON}
										onClick={handleDownload}
									>
										{__("Download")}
									</button>
								</Show>
							</>
						}
					>
						<button
							type="button"
							onClick={() => leaveEditor(stopEditing)}
							class={SECONDARY_BUTTON}
						>
							{__("Close Editor")}
						</button>
						<button
							type="button"
							onClick={() => void save()}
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
					inert={props.isCovered}
					class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-2 backdrop-blur-xs sm:p-4"
				>
					<FilePreviewModalContent
						item={item}
						isCovered={props.isCovered}
						confirm={props.confirm}
						onClose={props.onClose}
						onSaved={props.onSaved}
						onDownload={props.onDownload}
					/>
				</div>
			)}
		</Show>
	);
}
