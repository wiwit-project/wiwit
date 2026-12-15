<x-filament::section :aside="true" heading="Currency"
    description="The currency your transactions are recorded and reported in, and how it is shown.">
    <form wire:submit.prevent="submit" class="space-y-6">

        {{ $this->form }}

        <div class="text-right">
            <x-filament::button type="submit">
                Save
            </x-filament::button>
        </div>
    </form>
</x-filament::section>
