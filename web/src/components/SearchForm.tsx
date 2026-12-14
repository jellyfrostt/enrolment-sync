import { useState, type SubmitEvent } from 'react';

interface Props {
  value: string;
  onSearch: (q: string) => void;
}

/**
 * Search by email or course code. It searches on submit (Enter or the button), not on every
 * keystroke, because each search makes the server scan the whole preview (up to 200k rows).
 */
export function SearchForm({ value, onSearch }: Props) {
  const [text, setText] = useState(value);

  function handleSubmit(event: SubmitEvent<HTMLFormElement>) {
    event.preventDefault();
    onSearch(text.trim());
  }

  return (
    <form role="search" className="search" onSubmit={handleSubmit}>
      <label htmlFor="row-search">Search email or course</label>
      <input
        id="row-search"
        type="search"
        value={text}
        placeholder="e.g. jane@example.com or CS101"
        onChange={(event) => {
          setText(event.target.value);
        }}
      />
      <button type="submit">Search</button>
      {value !== '' && (
        <button
          type="button"
          onClick={() => {
            setText('');
            onSearch('');
          }}
        >
          Clear search
        </button>
      )}
    </form>
  );
}
