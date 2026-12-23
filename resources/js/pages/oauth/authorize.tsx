import { Head, setLayoutProps } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { approve, deny } from '@/routes/passport/authorizations';

type Props = {
    client: { id: string; name: string };
    scopes: { id: string; description: string }[];
    state: string | null;
    authToken: string;
    csrfToken: string;
};

export default function Authorize({
    client,
    scopes,
    state,
    authToken,
    csrfToken,
}: Props) {
    setLayoutProps({
        title: `Authorize ${client.name}`,
        description: `${client.name} is asking for access to your account.`,
    });

    const hiddenFields = (
        <>
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="state" value={state ?? ''} />
            <input type="hidden" name="client_id" value={client.id} />
            <input type="hidden" name="auth_token" value={authToken} />
        </>
    );

    return (
        <>
            <Head title={`Authorize ${client.name}`} />

            <div className="space-y-6">
                {scopes.length > 0 && (
                    <div className="space-y-2 text-sm">
                        <p>It will be able to:</p>
                        <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                            {scopes.map((scope) => (
                                <li key={scope.id}>{scope.description}</li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* Plain forms: the response redirects to another origin, which an Inertia visit cannot follow. */}
                <div className="grid gap-3">
                    <form method="post" action={approve.url()}>
                        {hiddenFields}
                        <Button type="submit" className="w-full">
                            Authorize
                        </Button>
                    </form>

                    <form method="post" action={deny.url()}>
                        {hiddenFields}
                        <input type="hidden" name="_method" value="DELETE" />
                        <Button
                            type="submit"
                            variant="outline"
                            className="w-full"
                        >
                            Cancel
                        </Button>
                    </form>
                </div>
            </div>
        </>
    );
}
