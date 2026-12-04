package nginx

import (
	"errors"
	"fmt"
	"net/url"
	"os"
	"regexp"
	"strings"
	"vasmax/internal/security"
)

var redirectPathPattern = regexp.MustCompile(`^/[A-Za-z0-9/_.%~-]*$`)

// AddRedirect adds a 302 redirect rule to the Nginx config.
// sourcePath must start with "/" and contain no "..".
// targetURL must start with "http://" or "https://".
func (m *Manager) AddRedirect(domain, sourcePath, targetURL string) error {
	if err := validateRedirectInput(sourcePath, targetURL); err != nil {
		return err
	}

	m.mu.Lock()
	defer m.mu.Unlock()

	confPath, _, err := m.ExistingConfig(domain)
	if err != nil {
		return err
	}

	data, err := os.ReadFile(confPath)
	if err != nil {
		return fmt.Errorf("failed to read nginx config: %w", err)
	}

	tag := redirectTag(sourcePath)
	block := generateRedirectBlock(tag, sourcePath, targetURL)
	marker := "# --- END LOCATIONS ---"
	content := string(data)

	if !strings.Contains(content, marker) {
		return fmt.Errorf("nginx config missing location marker")
	}

	// Remove existing redirect for this path if present.
	content, _ = removeMarkedBlock(content, tag, redirectLocation(sourcePath))
	content = strings.Replace(content, marker, block+"\n"+marker, 1)

	if err := m.writeRedirectConfig(confPath, data, content); err != nil {
		return err
	}

	if m.logger != nil {
		m.logger.Infof("added redirect to the nginx config for %s", domain)
	}
	return nil
}

// RemoveRedirect removes a redirect rule from the Nginx config.
func (m *Manager) RemoveRedirect(domain, sourcePath string) error {
	if err := validateRedirectPath(sourcePath); err != nil {
		return err
	}

	m.mu.Lock()
	defer m.mu.Unlock()

	confPath, _, err := m.ExistingConfig(domain)
	if err != nil {
		return err
	}

	data, err := os.ReadFile(confPath)
	if err != nil {
		return fmt.Errorf("failed to read nginx config: %w", err)
	}

	tag := redirectTag(sourcePath)
	content, removed := removeMarkedBlock(string(data), tag, redirectLocation(sourcePath))
	if !removed {
		return nil
	}
	if err := m.writeRedirectConfig(confPath, data, content); err != nil {
		return err
	}

	if m.logger != nil {
		m.logger.Infof("removed redirect from the nginx config for %s", domain)
	}
	return nil
}

func (m *Manager) writeRedirectConfig(path string, previous []byte, content string) error {
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() {
		return fmt.Errorf("refusing to replace an unavailable or non-regular nginx config: %s", path)
	}
	mode := info.Mode().Perm()
	if err := security.AtomicWrite(path, []byte(content), mode); err != nil {
		return fmt.Errorf("failed to write nginx config: %w", err)
	}
	if err := m.Reload(); err != nil {
		return errors.Join(err, security.AtomicWrite(path, previous, mode))
	}
	return nil
}

// validateRedirectInput validates redirect source path and target URL.
func validateRedirectInput(sourcePath, targetURL string) error {
	if err := validateRedirectPath(sourcePath); err != nil {
		return err
	}
	target, err := url.Parse(targetURL)
	if err != nil || (target.Scheme != "http" && target.Scheme != "https") ||
		target.Hostname() == "" || target.User != nil || strings.ContainsAny(targetURL, "\x00\r\n\t \\\"$") {
		return fmt.Errorf("target must be an HTTP or HTTPS URL without credentials or nginx variables")
	}
	return nil
}

func validateRedirectPath(path string) error {
	if !redirectPathPattern.MatchString(path) || strings.Contains(path, "..") {
		return fmt.Errorf("invalid redirect source path")
	}
	return nil
}

func redirectLocation(path string) func(string) bool {
	return func(block string) bool {
		return strings.Contains(block, "location = "+path+" {")
	}
}

// redirectTag generates a unique tag for a redirect block.
func redirectTag(sourcePath string) string {
	safe := strings.ReplaceAll(sourcePath, "/", "_")
	return "REDIRECT" + safe
}

// generateRedirectBlock generates a redirect location block.
func generateRedirectBlock(tag, sourcePath, targetURL string) string {
	var b strings.Builder
	b.WriteString(fmt.Sprintf("    # --- BEGIN %s ---\n", tag))
	b.WriteString(fmt.Sprintf("    location = %s {\n", sourcePath))
	fmt.Fprintf(&b, "        return 302 %q;\n", targetURL)
	b.WriteString("    }\n")
	b.WriteString(fmt.Sprintf("    # --- END %s ---\n", tag))
	return b.String()
}
