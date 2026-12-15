<details class="cb-notes">
    <summary>Count by notes</summary>
    <div>
        @foreach($notes as $note)
            <label>{{ number_format($note) }} ×
                <input type="number" name="notes[{{ $id }}][{{ $note }}]" value="{{ old("notes.$id.$note") }}" min="0" step="1" inputmode="numeric" data-note="{{ $note }}">
            </label>
        @endforeach
        <label>Coins (Rs.)
            <input type="number" name="notes[{{ $id }}][coins]" value="{{ old("notes.$id.coins") }}" min="0" step="0.01" inputmode="decimal" data-note="1">
        </label>
    </div>
</details>
