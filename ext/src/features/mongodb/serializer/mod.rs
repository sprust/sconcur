//! Converting between BSON and PHP in both directions.
//!
//! Inbound, a document arrives as the PHP value the task was called with
//! (`crate::dto::Value`): an array, with the values BSON has and PHP does not —
//! an id, a date, a decimal — as `SConcur\Features\Mongodb\Bson\*` objects whose public
//! properties carry their parts. Outbound, a document is built as the same kind
//! of value for the result: an associative array whose BSON-only values are
//! `SConcur\Features\Mongodb\Bson\*` objects with their declared properties, so nothing decodes
//! on the PHP side.

pub mod from_value;
pub mod to_value;

pub use from_value::{bson_from_value, document_from_value, documents_from_value};
pub use to_value::{document_value, documents_value};

/// The classes an inbound object may name and an outbound object is created
/// as. Kept together because both directions have to agree on them exactly, and
/// a typo would surface as a silently mistyped value rather than an error.
pub mod classes {
    pub const OBJECT_ID: &str = r"SConcur\Features\Mongodb\Bson\ObjectId";
    pub const UTC_DATE_TIME: &str = r"SConcur\Features\Mongodb\Bson\UTCDateTime";
    pub const BINARY: &str = r"SConcur\Features\Mongodb\Bson\Binary";
    pub const REGEX: &str = r"SConcur\Features\Mongodb\Bson\Regex";
    pub const TIMESTAMP: &str = r"SConcur\Features\Mongodb\Bson\Timestamp";
    pub const DECIMAL128: &str = r"SConcur\Features\Mongodb\Bson\Decimal128";
    pub const JAVASCRIPT: &str = r"SConcur\Features\Mongodb\Bson\Javascript";
    pub const MIN_KEY: &str = r"SConcur\Features\Mongodb\Bson\MinKey";
    pub const MAX_KEY: &str = r"SConcur\Features\Mongodb\Bson\MaxKey";
    pub const INT64: &str = r"SConcur\Features\Mongodb\Bson\Int64";
}
