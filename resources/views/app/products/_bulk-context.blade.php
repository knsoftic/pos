{{-- What every bulk form carries besides the ids: the list's filters (for
     "all N matching" and for coming back to the same list) and the page. --}}
@csrf
@foreach ($filters as $key => $value)
    <input type="hidden" name="filter[{{ $key }}]" value="{{ $value }}">
@endforeach
<input type="hidden" name="per_page" value="{{ $perPage }}">
<input type="hidden" name="page" value="{{ $products->currentPage() }}">
