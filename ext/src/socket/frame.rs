//! One length-prefixed frame is a
//! big-endian uint32 byte count followed by that many payload bytes.

use tokio::io::{AsyncReadExt, AsyncWriteExt};

/// The fixed size of the length prefix.
const FRAME_LENGTH_SIZE: usize = 4;

/// Bounds the initial allocation per frame so a remote peer cannot trigger
/// multi-megabyte allocation by sending only a 4-byte length prefix.
const INITIAL_FRAME_CAPACITY: usize = 64 * 1024;

#[derive(Debug)]
pub enum FrameError {
    /// The stream ended on a frame boundary, or the peer went away — a clean end
    /// rather than a failure.
    Closed,
    /// The declared length exceeds maxMessageBytes, so a malicious or buggy peer
    /// cannot make the server allocate an arbitrarily large buffer.
    TooLarge,
    Failed(String),
}

/// Reads one frame. `max_bytes` of 0 or less means no limit.
pub async fn read_frame<R>(reader: &mut R, max_bytes: i64) -> Result<Vec<u8>, FrameError>
where
    R: tokio::io::AsyncRead + Unpin,
{
    let mut header = [0_u8; FRAME_LENGTH_SIZE];

    match reader.read_exact(&mut header).await {
        Ok(_) => {}
        Err(error) if is_closed(&error) => return Err(FrameError::Closed),
        Err(error) => return Err(FrameError::Failed(error.to_string())),
    }

    // Kept unsigned and compared in the u64 domain: a length with the high bit
    // set must not become a negative signed value, slip past the size check and
    // ask for an absurd allocation — a remote crash from a crafted prefix.
    let length = u32::from_be_bytes(header);

    if max_bytes > 0 && length as u64 > max_bytes as u64 {
        return Err(FrameError::TooLarge);
    }

    if length == 0 {
        return Ok(Vec::new());
    }

    let expected = length as usize;

    if expected <= INITIAL_FRAME_CAPACITY {
        let mut payload = vec![0_u8; expected];

        match reader.read_exact(&mut payload).await {
            Ok(_) => Ok(payload),
            // A stream that ends mid-frame is still an end, not a protocol error,
            // and is reported as a clean close.
            Err(error) if is_closed(&error) => Err(FrameError::Closed),
            Err(error) => Err(FrameError::Failed(error.to_string())),
        }
    } else {
        // Large frames grow incrementally as bytes actually arrive, preventing
        // 4-byte OOM amplification when a peer advertises a huge length and
        // stalls or disconnects.
        let mut payload = Vec::with_capacity(INITIAL_FRAME_CAPACITY);
        let mut limited = reader.take(length as u64);

        match limited.read_to_end(&mut payload).await {
            Ok(read) if read == expected => Ok(payload),
            Ok(_) => Err(FrameError::Closed),
            Err(error) if is_closed(&error) => Err(FrameError::Closed),
            Err(error) => Err(FrameError::Failed(error.to_string())),
        }
    }
}

/// Writes one frame in a single call (length prefix + payload), so a frame is
/// never split into two writes on the wire.
pub async fn write_frame<W>(writer: &mut W, payload: &[u8]) -> Result<(), String>
where
    W: tokio::io::AsyncWrite + Unpin,
{
    let length = u32::try_from(payload.len())
        .map_err(|_| format!("frame payload length {} exceeds u32::MAX", payload.len()))?;

    let mut buffer = Vec::with_capacity(FRAME_LENGTH_SIZE + payload.len());

    buffer.extend_from_slice(&length.to_be_bytes());
    buffer.extend_from_slice(payload);

    writer
        .write_all(&buffer)
        .await
        .map_err(|error| error.to_string())
}

/// Whether a read error means the connection ended normally — the peer closed,
/// our own read side went away, or the idle deadline elapsed. All of those
/// finish the stream cleanly rather than as an error the handler must see.
fn is_closed(error: &std::io::Error) -> bool {
    matches!(
        error.kind(),
        std::io::ErrorKind::UnexpectedEof
            | std::io::ErrorKind::ConnectionReset
            | std::io::ErrorKind::ConnectionAborted
            | std::io::ErrorKind::BrokenPipe
            | std::io::ErrorKind::NotConnected
            | std::io::ErrorKind::TimedOut
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn large_frame_round_trips_and_truncated_huge_header_returns_closed() {
        let payload = vec![b'x'; INITIAL_FRAME_CAPACITY + 4096];
        let mut wire = Vec::new();
        write_frame(&mut wire, &payload).await.unwrap();

        let mut cursor = std::io::Cursor::new(wire);
        let decoded = read_frame(&mut cursor, 0).await.unwrap();
        assert_eq!(decoded, payload);

        // 256 MiB length prefix with 0 bytes following: must return Closed
        // without allocating 256 MiB.
        let huge_prefix = (256_u32 * 1024 * 1024).to_be_bytes().to_vec();
        let mut truncated = std::io::Cursor::new(huge_prefix);
        assert!(matches!(read_frame(&mut truncated, 0).await, Err(FrameError::Closed)));
    }
}
