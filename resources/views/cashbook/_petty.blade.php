@php $today = date('Y-m-d'); @endphp
@if($petty)
    <div class="cb-two no-print">
        <form method="POST" action="{{ route('cashbook.petty.expense') }}" enctype="multipart/form-data" class="dlv-card">
            @csrf
            <h2>Money spent</h2>
            @if($canAddExpense)
                <div class="dlv-grid">
                    <label class="dlv-field">Amount (Rs.)
                        <input type="number" name="amount" min="0.01" step="0.01" required>
                    </label>
                    <label class="dlv-field">Date
                        <input type="date" name="date" value="{{ old('date', $today) }}" max="{{ $today }}" required>
                    </label>
                    <label class="dlv-field">Category
                        <select name="expense_category_id" required>
                            <option value="">Choose</option>
                            @foreach($expenseCategories as $id => $name)
                                <option value="{{ $id }}" {{ (string) old('expense_category_id') === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if(count($locations) > 1)
                        <label class="dlv-field">Location
                            <select name="location_id" required>
                                @foreach($locations as $id => $name)
                                    <option value="{{ $id }}" {{ (string) old('location_id') === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
                                @endforeach
                            </select>
                        </label>
                    @else
                        @foreach($locations as $id => $name)
                            <input type="hidden" name="location_id" value="{{ $id }}">
                        @endforeach
                    @endif
                    <label class="dlv-field wide">What for, and who to
                        <input type="text" name="note" maxlength="190" value="{{ old('note') }}" required>
                    </label>
                    <label class="dlv-field wide">Bill photo or PDF (optional)
                        <input type="file" name="document" accept=".jpg,.jpeg,.png,.pdf">
                    </label>
                </div>
                <button type="submit" class="dlv-btn main">Save expense</button>
            @else
                <p class="dlv-muted">You need permission to add expenses.</p>
            @endif
        </form>

        <div>
            <form method="POST" action="{{ route('cashbook.petty.top_up') }}" class="dlv-card">
                @csrf
                <h2>In the box now: Rs. {{ $money($pettyBalance) }}</h2>
                <div class="dlv-grid">
                    <label class="dlv-field">Top-up amount (Rs.)
                        <input type="number" name="amount" min="0.01" step="0.01" required>
                    </label>
                    <label class="dlv-field">Date
                        <input type="date" name="date" value="{{ $today }}" max="{{ $today }}" required>
                    </label>
                    <label class="dlv-field wide">Money came from
                        <select name="from_account" required>
                            <option value="">Choose an account</option>
                            @foreach($accounts as $id => $name)
                                @if((int) $id !== (int) $petty->id)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                </div>
                <button type="submit" class="dlv-btn main">Top up petty cash</button>
            </form>
        </div>
    </div>
@endif

<details class="dlv-card no-print" {{ $petty ? '' : 'open' }}>
    <summary style="cursor:pointer;font-weight:800;">{{ $petty ? 'Petty cash account: '.$petty->name : 'Choose the petty cash account' }}</summary>
    <form method="POST" action="{{ route('cashbook.petty.account') }}" style="margin-top:14px;">
        @csrf
        <div class="dlv-grid">
            <label class="dlv-field">Use an account you already have
                <select name="account_id">
                    <option value="">Make a new account</option>
                    @foreach($accounts as $id => $name)
                        <option value="{{ $id }}" {{ $petty && (int) $petty->id === (int) $id ? 'selected' : '' }}>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="dlv-field">Name for a new account
                <input type="text" name="name" maxlength="100" value="{{ $petty ? '' : 'Petty Cash' }}">
            </label>
        </div>
        <button type="submit" class="dlv-btn" style="margin-top:14px;">Save</button>
    </form>
</details>
