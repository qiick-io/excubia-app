import { router, useForm } from '@inertiajs/react';
import { BellOff, Undo2 } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DatePicker } from '@/components/admin/date-picker';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { FINDING_DISMISSAL_KINDS } from '@/enums/finding-dismissal-kind';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { hasInvalidDateDraft } from '@/lib/date-format';

/** Captures the user's dismissal decision in the finding drawer and lets them undo it. */
export function FindingDismissalDialog({
    findingId,
    isDismissed,
    url,
}: {
    findingId: number;
    isDismissed: boolean;
    url: string;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const fieldId = useId();
    const kindRef = useRef<HTMLButtonElement>(null);
    const reasonRef = useRef<HTMLTextAreaElement>(null);
    const actionId = `finding-dismissal-${findingId}`;
    const returnFocus = useReturnFocus(`#${actionId}`);
    const form = useForm({
        is_dismissed: true,
        kind: '',
        reason: '',
        until: '',
    });

    const changeOpen = (nextOpen: boolean): void => {
        setOpen(nextOpen);

        if (!nextOpen) {
            form.reset();
            form.clearErrors();
        }
    };

    return (
        <Dialog open={open} onOpenChange={changeOpen}>
            {isDismissed ? (
                <Button
                    id={actionId}
                    type="button"
                    variant="outline"
                    onClick={() =>
                        router.patch(
                            url,
                            { is_dismissed: false },
                            { preserveScroll: true, preserveState: true },
                        )
                    }
                >
                    <Undo2 className="size-4" />
                    {t('findings.undismiss')}
                </Button>
            ) : (
                <DialogTrigger asChild>
                    <Button id={actionId} type="button" variant="outline">
                        <BellOff className="size-4" />
                        {t('findings.dismiss')}
                    </Button>
                </DialogTrigger>
            )}
            <DialogContent
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
            >
                <form
                    aria-label={t('findings.dismissTitle')}
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (hasInvalidDateDraft(event.currentTarget)) {
                            return;
                        }

                        form.patch(url, {
                            preserveScroll: true,
                            preserveState: true,
                            onError: (errors) => {
                                if (errors.kind) {
                                    kindRef.current?.focus();
                                } else if (errors.reason) {
                                    reasonRef.current?.focus();
                                }
                            },
                            onSuccess: () => changeOpen(false),
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('findings.dismissTitle')}</DialogTitle>
                        <DialogDescription>
                            {t('findings.dismissDescription')}
                        </DialogDescription>
                    </DialogHeader>
                    <FieldGroup className="gap-3">
                        <FieldDescription>
                            {t('findings.requiredHint')}
                        </FieldDescription>
                        <Field
                            data-invalid={form.errors.kind ? true : undefined}
                        >
                            <FieldLabel htmlFor={`${fieldId}-kind`}>
                                {t('findings.dismissalKind')}
                                <span aria-hidden="true">{' *'}</span>
                            </FieldLabel>
                            <Select
                                name="kind"
                                required
                                value={form.data.kind}
                                onValueChange={(kind) => {
                                    form.setData('kind', kind);
                                    form.clearErrors('kind');
                                }}
                            >
                                <SelectTrigger
                                    ref={kindRef}
                                    id={`${fieldId}-kind`}
                                    aria-invalid={Boolean(form.errors.kind)}
                                    aria-describedby={
                                        form.errors.kind
                                            ? `${fieldId}-kind-error`
                                            : undefined
                                    }
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'findings.chooseDismissalKind',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {FINDING_DISMISSAL_KINDS.map((kind) => (
                                        <SelectItem key={kind} value={kind}>
                                            {t(
                                                `findings.dismissalKinds.${kind}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <FieldError id={`${fieldId}-kind-error`}>
                                {form.errors.kind}
                            </FieldError>
                        </Field>
                        <Field
                            data-invalid={form.errors.reason ? true : undefined}
                        >
                            <FieldLabel htmlFor={`${fieldId}-reason`}>
                                {t('findings.reason')}
                                <span aria-hidden="true">{' *'}</span>
                            </FieldLabel>
                            <Textarea
                                ref={reasonRef}
                                id={`${fieldId}-reason`}
                                name="reason"
                                value={form.data.reason}
                                maxLength={500}
                                required
                                placeholder={t('findings.reasonPlaceholder')}
                                onChange={(event) => {
                                    form.setData('reason', event.target.value);
                                    form.clearErrors('reason');
                                }}
                                aria-invalid={Boolean(form.errors.reason)}
                                aria-describedby={
                                    form.errors.reason
                                        ? `${fieldId}-reason-error`
                                        : undefined
                                }
                            />
                            <FieldError id={`${fieldId}-reason-error`}>
                                {form.errors.reason}
                            </FieldError>
                        </Field>
                        <div className="grid gap-2">
                            <DatePicker
                                label={t('findings.until')}
                                name="until"
                                value={form.data.until || null}
                                onChange={(value) =>
                                    form.setData('until', value ?? '')
                                }
                                min={new Date().toISOString().slice(0, 10)}
                                error={form.errors.until}
                            />
                            <FieldDescription>
                                {t('findings.untilHint')}
                            </FieldDescription>
                        </div>
                    </FieldGroup>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                {t('findings.cancel')}
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing}>
                            {t('findings.confirmDismiss')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
