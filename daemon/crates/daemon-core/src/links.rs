pub const DOCS_URL: &str = match option_env!("ATHELNOS_DOCS_URL") {
    Some(url) if !url.is_empty() => url,
    _ => "",
};

pub fn docs(topic: &str) -> String {
    let topic = topic.trim_start_matches('/');
    if DOCS_URL.is_empty() {
        format!("docs/daemon/{topic}")
    } else {
        format!("{}/{}", DOCS_URL.trim_end_matches('/'), topic)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn docs_links_join_cleanly() {
        if DOCS_URL.is_empty() {
            assert_eq!(docs("/firewall"), "docs/daemon/firewall");
        } else {
            assert_eq!(docs("/firewall"), format!("{DOCS_URL}/firewall"));
        }
    }
}
