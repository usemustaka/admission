import { useForm } from '@inertiajs/react';
import { FormField } from '@/components/form-field';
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
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toastFirstError } from '@/hooks/use-flash-toast';
import { bulkDelete, destroy } from '@/routes/admin/registrants';

/** What to type to confirm deleting several registrants at once. */
const BULK_CONFIRMATION = 'HAPUS';

const normalize = (value: string) =>
    value.trim().replace(/\s+/g, ' ').toLowerCase();

/**
 * Deletes one registrant (`ids` omitted) or the ticked ones. The deletion is permanent, so the staff member has to
 * type the child's name (or HAPUS for several). A reason is required and kept as a private note on the child; the
 * parent's login can go too, but only when that parent has no other registration.
 */
export function DeleteRegistrantDialog({
    open,
    onOpenChange,
    registrantId,
    ids,
    name,
    onDone,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    registrantId?: number;
    ids?: number[];
    name?: string;
    onDone?: () => void;
}) {
    const form = useForm({
        reason: '',
        confirmation: '',
        delete_account: false,
        ids: ids ?? [],
    });
    const errors = form.errors as Record<string, string>;
    const bulk = registrantId === undefined;
    const label = bulk
        ? `${ids?.length ?? 0} pendaftar`
        : (name ?? 'pendaftar ini');
    const expected = bulk ? BULK_CONFIRMATION : (name ?? '');
    const confirmed =
        expected !== '' &&
        normalize(form.data.confirmation) === normalize(expected);

    function changeOpen(next: boolean) {
        if (!next) {
            form.reset();
        }

        onOpenChange(next);
    }

    function submit() {
        form.transform((data) =>
            bulk
                ? data
                : {
                      reason: data.reason,
                      confirmation: data.confirmation,
                      delete_account: data.delete_account,
                  },
        );
        form.setData('ids', ids ?? []);

        const options = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onOpenChange(false);
                onDone?.();
            },
            onError: (formErrors: Record<string, string>) =>
                toastFirstError(formErrors, (key) =>
                    ['reason', 'ids', 'registrant', 'confirmation'].includes(
                        key,
                    ),
                ),
        };

        if (bulk) {
            form.post(bulkDelete().url, options);
        } else {
            form.delete(destroy(registrantId).url, options);
        }
    }

    return (
        <Dialog open={open} onOpenChange={changeOpen}>
            <DialogContent>
                <form
                    className="grid gap-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Hapus {label}?</DialogTitle>
                        <DialogDescription>
                            Penghapusan ini permanen. Data pendaftaran, tagihan,
                            dan berkas yang diunggah ikut terhapus dan tidak
                            bisa dikembalikan. Yang sudah ditempatkan sebagai
                            siswa atau sudah ada pembayarannya tidak akan
                            dihapus.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField
                        label="Alasan"
                        required
                        error={errors.reason ?? errors.ids}
                    >
                        {(control) => (
                            <Textarea
                                className="min-h-20"
                                placeholder="Mis. data uji coba, ganda, atau tidak valid"
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                                {...control}
                            />
                        )}
                    </FormField>
                    <label className="flex items-start gap-3 text-sm">
                        <Switch
                            checked={form.data.delete_account}
                            onCheckedChange={(checked) =>
                                form.setData('delete_account', checked)
                            }
                        />
                        <span>
                            <span className="font-semibold">
                                Hapus juga akun login orang tua
                            </span>
                            <span className="block text-muted-foreground">
                                Hanya bila orang tua itu tidak punya pendaftar
                                lain.
                            </span>
                        </span>
                    </label>
                    <FormField
                        label={
                            bulk
                                ? `Ketik ${BULK_CONFIRMATION} untuk menghapus permanen`
                                : `Ketik "${expected}" untuk menghapus permanen`
                        }
                        required
                        error={errors.confirmation}
                    >
                        {(control) => (
                            <Input
                                autoComplete="off"
                                placeholder={expected}
                                value={form.data.confirmation}
                                onChange={(event) =>
                                    form.setData(
                                        'confirmation',
                                        event.target.value,
                                    )
                                }
                                {...control}
                            />
                        )}
                    </FormField>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => changeOpen(false)}
                        >
                            Batal
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing || !confirmed}
                        >
                            {form.processing && <Spinner />}
                            Hapus permanen
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
