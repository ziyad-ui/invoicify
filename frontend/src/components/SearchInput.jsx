import React from "react";
import { IconSearch, IconClose } from "./icons.jsx";

/** Reusable search input matching the app's border-gray-200 toolbar style. */
export default function SearchInput({ value, onChange, placeholder = "Search…", ariaLabel, className = "" }) {
  return (
    <div className={`flex h-10 items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/20 ${className}`}>
      <IconSearch width={16} height={16} className="shrink-0 text-gray-400" />
      <input
        type="text"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        placeholder={placeholder}
        aria-label={ariaLabel || placeholder}
        className="w-full bg-transparent text-sm text-ink outline-none placeholder:text-gray-400"
      />
      {value && (
        <button
          type="button"
          onClick={() => onChange("")}
          aria-label="Clear search"
          className="shrink-0 text-gray-400 hover:text-ink"
        >
          <IconClose width={14} height={14} />
        </button>
      )}
    </div>
  );
}
