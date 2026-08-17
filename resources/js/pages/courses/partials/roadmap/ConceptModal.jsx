import { useEffect, useRef, useState } from 'react';
import { ChevronDown, Plus, Save, X } from 'lucide-react';
import { TransText } from '@/components/TransText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    DESC_MAX,
    EMOJI_MAX,
    ICON_KEYS,
    ICON_MAP,
    NAME_MAX,
    TYPE_MAX,
    getRandomIconKey,
    isNearLimit,
} from './conceptHelpers';

export default function ConceptModal({
    course,
    open,
    onOpenChange,
    form,
    setForm,
    onSubmit,
    isEditing = false,
}) {
    const [isPickerOpen, setIsPickerOpen] = useState(false);
    const pickerRef = useRef(null);

    // Auto-select a random icon key when creating a new concept if no icon is set
    useEffect(() => {
        if (open && !isEditing && !form.emoji) {
            setForm((prev) => ({ ...prev, emoji: getRandomIconKey() }));
        }
    }, [open, isEditing]);

    // Close popover when clicking outside
    useEffect(() => {
        function handleClickOutside(e) {
            if (pickerRef.current && !pickerRef.current.contains(e.target)) {
                setIsPickerOpen(false);
            }
        }
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const update = (field) => (e) =>
        setForm((prev) => ({ ...prev, [field]: e.target.value }));

    const isOverLimit =
        form.title.length > NAME_MAX ||
        (form.emoji && form.emoji.length > EMOJI_MAX) ||
        form.description.length > DESC_MAX ||
        form.type.length > TYPE_MAX;

    const isDisabled = !form.title.trim() || isOverLimit;

    // Resolve currently selected icon component
    const SelectedIconComponent = ICON_MAP[form.emoji] || null;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {isEditing ? (
                            <TransText
                                en="Edit Concept"
                                fr="Edit Concept"
                                ar="Edit Concept"
                            />
                        ) : (
                            <TransText
                                en="Add Concept"
                                fr="Add Concept"
                                ar="Add Concept"
                            />
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {isEditing ? (
                            <TransText
                                en="Update this concept's details."
                                fr="Update this concept's details."
                                ar="Update this concept's details."
                            />
                        ) : (
                            <TransText
                                en="Add a new concept to this course roadmap."
                                fr="Add a new concept to this course roadmap."
                                ar="Add a new concept to this course roadmap."
                            />
                        )}
                    </DialogDescription>
                </DialogHeader>

                {/* Non-form div container to completely eliminate native browser form submission */}
                <div className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-[1fr_auto]">
                        <Field
                            label={
                                <TransText en="Name" fr="Name" ar="Name" />
                            }
                            counter={
                                <CharCounter
                                    current={form.title.length}
                                    max={NAME_MAX}
                                />
                            }
                        >
                            <Input
                                value={form.title}
                                name="title"
                                onChange={update('title')}
                                placeholder="e.g. Introduction to JavaScript"
                                required
                            />
                        </Field>

                        {/* Interactive Yellow SVG Icon Picker Field */}
                        <Field
                            label={
                                <TransText en="Icon" fr="Icon" ar="Icon" />
                            }
                        >
                            <div className="relative" ref={pickerRef}>
                                <button
                                    type="button"
                                    onClick={() => setIsPickerOpen((prev) => !prev)}
                                    className="flex h-9 w-20 cursor-pointer items-center justify-between rounded-md border border-input bg-card px-3 text-sm shadow-xs transition-colors hover:border-alpha focus:outline-none focus:ring-2 focus:ring-alpha/40"
                                >
                                    <span className="flex items-center gap-1.5">
                                        {SelectedIconComponent ? (
                                            <SelectedIconComponent className="size-5 text-alpha" />
                                        ) : (
                                            <span className="text-base">{form.emoji || '🚀'}</span>
                                        )}
                                    </span>
                                    <ChevronDown
                                        className="size-3.5 text-muted-foreground transition-transform duration-200"
                                        style={{ transform: isPickerOpen ? 'rotate(180deg)' : 'none' }}
                                    />
                                </button>

                                 {/* Popover Grid of Categorized Yellow SVG Icons */}
                                {isPickerOpen && (
                                    <div className="absolute right-0 top-full z-50 mt-2 w-72 sm:w-[320px] rounded-xl border border-border bg-card p-3 shadow-xl backdrop-blur-md overflow-x-hidden box-border">
                                        <div className="mb-2.5 flex items-center justify-between border-b border-border/60 pb-1.5">
                                            <span className="text-[11px] font-bold uppercase tracking-wider text-muted-foreground">
                                                Select Concept Icon
                                            </span>
                                            <span className="text-[10px] text-muted-foreground">
                                                {ICON_KEYS.length} available
                                            </span>
                                        </div>

                                        <div className="grid grid-cols-6 gap-1.5 max-h-64 overflow-x-hidden overflow-y-auto box-border p-1">
                                            {ICON_KEYS.map((key) => {
                                                const IconComp = ICON_MAP[key];
                                                const isSelected = form.emoji === key;

                                                return (
                                                    <button
                                                        key={key}
                                                        type="button"
                                                        onClick={() => {
                                                            setForm((prev) => ({ ...prev, emoji: key }));
                                                            setIsPickerOpen(false);
                                                        }}
                                                        className={`flex size-9 shrink-0 items-center justify-center rounded-lg border transition-all duration-150 hover:scale-105 ${
                                                            isSelected
                                                                ? 'border-alpha bg-alpha/15 text-alpha ring-2 ring-alpha/40 shadow-xs'
                                                                : 'border-border/60 bg-background/50 text-muted-foreground hover:border-alpha/60 hover:text-foreground'
                                                        }`}
                                                        title={key}
                                                    >
                                                        <IconComp className="size-4.5 text-alpha" />
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </Field>
                    </div>

                    <Field
                        label={
                            <TransText
                                en="Description"
                                fr="Description"
                                ar="Description"
                            />
                        }
                        counter={
                            <CharCounter
                                current={form.description.length}
                                max={DESC_MAX}
                            />
                        }
                    >
                        <textarea
                            value={form.description}
                            onChange={update('description')}
                            placeholder="What this concept covers and what learners will understand."
                            className="min-h-28 w-full resize-none rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        />
                    </Field>

                    <Field
                        label={
                            <TransText en="Type" fr="Type" ar="Type" />
                        }
                        counter={
                            <CharCounter
                                current={form.type.length}
                                max={TYPE_MAX}
                            />
                        }
                    >
                        <Input
                            value={form.type}
                            onChange={update('type')}
                            placeholder="e.g. theory, practice, project"
                        />
                    </Field>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            <X />
                            <TransText en="Cancel" fr="Cancel" ar="Cancel" />
                        </Button>
                        <Button
                            type="button"
                            onClick={onSubmit}
                            disabled={isDisabled}
                            className="bg-alpha"
                        >
                            {isEditing ? <Save /> : <Plus />}
                            {isEditing ? (
                                <TransText
                                    en="Save Changes"
                                    fr="Save Changes"
                                    ar="Save Changes"
                                />
                            ) : (
                                <TransText
                                    en="Create Concept"
                                    fr="Create Concept"
                                    ar="Create Concept"
                                />
                            )}
                        </Button>
                    </DialogFooter>
                </div>
            </DialogContent>
        </Dialog>
    );
}

function CharCounter({ current, max }) {
    const atLimit = current >= max;
    const near = !atLimit && isNearLimit(current, max);

    return (
        <span
            className={`text-xs tabular-nums ${
                atLimit
                    ? 'text-error'
                    : near
                      ? 'text-amber-500'
                      : 'text-muted-foreground'
            }`}
        >
            {current}/{max}
        </span>
    );
}

function Field({ label, counter, children }) {
    return (
        <div className="space-y-2">
            <div className="flex items-baseline justify-between gap-2">
                <Label>{label}</Label>
                {counter}
            </div>
            {children}
        </div>
    );
}
