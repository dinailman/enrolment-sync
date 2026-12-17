import { useEffect, useState } from 'react';

interface Props {
  label: string;
}

/** Shows that a long request is still running. The API doesn't report how far it is. */
export function Working({ label }: Props) {
  const [seconds, setSeconds] = useState(0);

  useEffect(() => {
    const start = Date.now();
    const timer = setInterval(() => setSeconds(Math.floor((Date.now() - start) / 1000)), 500);

    return () => clearInterval(timer);
  }, []);

  return (
    <div className="box">
      <p role="status">
        {label} A large file can take a minute. Please keep this page open.
      </p>
      <progress aria-label="Working" /> <span aria-hidden="true">{seconds} s</span>
    </div>
  );
}
